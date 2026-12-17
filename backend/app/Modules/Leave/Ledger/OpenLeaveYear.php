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
use App\Platform\Http\FieldError;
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

    /**
     * @param  int|null  $startMonth  the start month $year was worked out on, when the caller read it before this
     *                                transaction: a start changed since refuses (FieldError on `grant`), as the year
     *                                may no longer be the one meant
     */
    public function handle(Staff $staff, int $year, ?int $startMonth = null): void
    {
        Transactions::run(function () use ($staff, $year, $startMonth): void {
            // The start month first, held still and read as committed (L2 review m2), then the person.
            $month = $this->policies->holdStartMonth();
            if ($startMonth !== null && $startMonth !== $month) {
                throw new FieldError('grant', 'leave.balances.year_start_changed');
            }
            $locked = $this->writer->lock($staff->id);
            $joinedOn = $locked->joined_on === null ? null : CarbonImmutable::parse($locked->joined_on->toDateString());

            $opened = LeaveYearOpening::query()->where('staff_id', $locked->id)->where('leave_year', $year)->pluck('leave_type_id')->all();
            // In id order, never the display order: two openings at once (Grant now beside the daily run) lock each
            // type's version in the same order, even when a type is moved between their reads (review minor 8).
            $typeIds = LeaveType::query()->whereNull('archived_at')->whereNotIn('id', $opened)->orderBy('id')->pluck('id')->all();

            foreach ($typeIds as $typeId) {
                $type = LeaveType::query()->whereKey($typeId)->sharedLock()->first();
                if ($type === null || $type->archived_at !== null) {
                    continue;
                }

                if ($this->policies->for($type, $year) === null) {
                    continue;
                }

                // Years skipped since their last opening (the type archived, or they were, for a whole leave year)
                // are opened first with nothing granted, each closing the year before it, so last opened year's
                // balance is carried or lapsed, never left behind (L2 review m3, ruling T168).
                $last = LeaveYearOpening::query()->where('staff_id', $locked->id)->where('leave_type_id', $type->id)->where('leave_year', '<', $year)->max('leave_year');
                for ($gap = is_int($last) ? $last + 1 : $year; $gap < $year; $gap++) {
                    $this->open($locked, $type, $this->lockedPolicy($type, $gap), $gap, $joinedOn, $month, grant: false);
                }

                $this->open($locked, $type, $this->lockedPolicy($type, $year), $year, $joinedOn, $month);
            }
        });
    }

    /**
     * Opens $year of the current school for every staff member not archived who has joined by today (a joiner is
     * opened on the day they join, T20), each in their own transaction. The daily run and Grant now (OpenLeaveYears,
     * GrantLeaveYear). One person's failure does not stop the rest (review minor 7): each later failure is reported, and
     * the first is thrown once everyone was tried, so the run still fails and the next one tries them again. A refusal
     * (the start month changed) is everyone's, so it stops the run at once, an earlier failure reported first.
     */
    public function everyone(int $year): void
    {
        $today = $this->clock->today()->toDateString();
        $startMonth = $this->policies->startMonth();
        $failed = null;

        Staff::query()->active()
            ->where(fn ($query) => $query->whereNull('joined_on')->orWhere('joined_on', '<=', $today))
            ->lazyById()
            ->each(function (Staff $staff) use ($year, $startMonth, &$failed): void {
                try {
                    $this->handle($staff, $year, $startMonth);
                } catch (FieldError $refused) {
                    // An earlier person's failure is not lost behind the refusal (Phase L re-review minor 2).
                    if ($failed !== null) {
                        report($failed);
                    }

                    throw $refused;
                } catch (\Throwable $e) {
                    $failed === null ? $failed = $e : report($e);
                }
            });

        if ($failed !== null) {
            throw $failed;
        }
    }

    /** The version in force for $type in $year, FOR UPDATE (one is: the caller checked, or a year before was opened). */
    private function lockedPolicy(LeaveType $type, int $year): LeavePolicyVersion
    {
        $inForce = $this->policies->for($type, $year) ?? throw new \LogicException("No policy of leave type [{$type->id}] is in force in {$year}.");

        return LeavePolicyVersion::query()->whereKey($inForce->id)->lockForUpdate()->firstOrFail();
    }

    private function open(Staff $staff, LeaveType $type, LeavePolicyVersion $policy, int $year, ?CarbonImmutable $joinedOn, int $startMonth, bool $grant = true): void
    {
        if ($policy->used_at === null) {
            $policy->forceFill(['used_at' => now()])->save();
        }

        // The year before closes, if it was opened for them: what is free of its waiting requests carries forward up
        // to the cap (nothing when it holds a return lapse) or lapses; the waiting days stay there until each request is decided (T19). A negative balance
        // stays as it is. Nothing is free in a year that was not opened for them.
        $before = $this->policies->isOpenedFor($staff->id, $type->id, $year - 1) ? $this->balances->one($staff->id, $type->id, $year - 1) : null;
        $free = $before === null ? 0.0 : max(0.0, $before->balance - $before->waiting);
        // A year they came back to after a year or more away carries nothing (D30, review I2).
        $carries = $policy->carries_forward && ! $this->policies->lapsedOnReturn($staff->id, $type->id, $year - 1);
        $carried = $carries ? min($free, $policy->carry_forward_cap ?? $free) : 0.0;

        $granted = $grant ? LeaveDays::proRata($policy->yearly_days, LeaveYear::monthsLeft($joinedOn, $year, $startMonth)) : 0.0;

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
