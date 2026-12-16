<?php

declare(strict_types=1);

namespace App\Modules\Leave\Ledger;

use App\Modules\Leave\Models\LeavePolicyVersion;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Models\LeaveYearOpening;
use App\Modules\Leave\Queries\LeaveBalances;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Modules\Leave\Support\LeaveDays;
use App\Modules\Leave\Support\LeaveYear;
use App\Modules\People\Models\Staff;
use App\Platform\Database\Transactions;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;

/**
 * Opens a leave year for one staff member (plan L2, T19 to T21): for each leave type not archived that has a policy
 * for the year and is not opened yet for them, it marks the policy version used, closes the year before (carrying its
 * free days forward up to the cap, lapsing the rest, holding back the days of its waiting requests), grants the year's
 * days (a share for a joiner, T20), and writes the opening. One transaction with the staff row locked, so the check
 * for an opening and its writing cannot interleave with another run: a second run changes nothing.
 *
 * Each type's row is held FOR SHARE and its version FOR UPDATE while it is opened, so a policy saved at the same moment
 * (SaveLeaveType locks the type first) is either in force before the opening reads it or refused after it.
 */
final readonly class OpenLeaveYear
{
    public function __construct(
        private LeaveLedgerWriter $writer,
        private LeavePolicies $policies,
        private LeaveBalances $balances,
        private SchoolClock $clock,
    ) {}

    public function handle(Staff $staff, int $year): void
    {
        Transactions::run(function () use ($staff, $year): void {
            $locked = $this->writer->lock($staff->id);
            $joinedOn = $locked->joined_on === null ? null : CarbonImmutable::parse($locked->joined_on->toDateString());
            $startMonth = $this->policies->startMonth();

            $opened = LeaveYearOpening::query()->where('staff_id', $locked->id)->where('leave_year', $year)->pluck('leave_type_id')->all();
            $typeIds = LeaveType::query()->whereNull('archived_at')->whereNotIn('id', $opened)->orderBy('position')->orderBy('id')->pluck('id')->all();

            foreach ($typeIds as $typeId) {
                $type = LeaveType::query()->whereKey($typeId)->sharedLock()->first();
                if ($type === null || $type->archived_at !== null) {
                    continue;
                }

                $inForce = $this->policies->for($type, $year);
                if ($inForce === null) {
                    continue;
                }

                $this->open($locked, $type, LeavePolicyVersion::query()->whereKey($inForce->id)->lockForUpdate()->firstOrFail(), $year, $joinedOn, $startMonth);
            }
        });
    }

    /**
     * Opens $year of the current school for every staff member not archived who has joined by today (a joiner is
     * opened on the day they join, T20), each in their own transaction. The daily run and Grant now (OpenLeaveYears,
     * GrantLeaveYear).
     */
    public function everyone(int $year): void
    {
        $today = $this->clock->today()->toDateString();

        Staff::query()->active()
            ->where(fn ($query) => $query->whereNull('joined_on')->orWhere('joined_on', '<=', $today))
            ->lazyById(200)
            ->each(fn (Staff $staff) => $this->handle($staff, $year));
    }

    private function open(Staff $staff, LeaveType $type, LeavePolicyVersion $policy, int $year, ?CarbonImmutable $joinedOn, int $startMonth): void
    {
        if ($policy->used_at === null) {
            $policy->forceFill(['used_at' => now()])->save();
        }

        // The year before closes, if it was opened for them: what is free of its waiting requests carries forward up
        // to the cap or lapses; the waiting days stay there until each request is decided (T19). A negative balance
        // stays as it is.
        $free = 0.0;
        $carried = 0.0;
        if (LeaveYearOpening::query()->where('staff_id', $staff->id)->where('leave_type_id', $type->id)->where('leave_year', $year - 1)->exists()) {
            $before = $this->balances->one($staff->id, $type->id, $year - 1);
            $free = max(0.0, $before->balance - $before->waiting);
            $carried = $policy->carries_forward ? min($free, $policy->carry_forward_cap ?? $free) : 0.0;
        }

        $granted = LeaveDays::proRata($policy->yearly_days, LeaveYear::monthsLeft($joinedOn, $year, $startMonth));

        // The opening first: every line of it points at it.
        $opening = LeaveYearOpening::query()->create([
            'staff_id' => $staff->id,
            'leave_type_id' => $type->id,
            'leave_year' => $year,
            'policy_version_id' => $policy->id,
            'granted_days' => $granted,
            'carried_days' => $carried,
            'opened_at' => now(),
        ]);

        if ($carried > 0) {
            $this->writer->carryOut($opening, $carried);
        }
        if ($free - $carried > 0) {
            $this->writer->lapseAtOpening($opening, $free - $carried);
        }
        if ($carried > 0) {
            $this->writer->carryIn($opening, $carried);
        }
        if ($granted > 0) {
            $this->writer->grant($opening, $granted);
        }
    }
}
