<?php

declare(strict_types=1);

namespace App\Modules\Leave\Actions;

use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Ledger\LeaveLedgerWriter;
use App\Modules\Leave\LedgerKind;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeavePolicyVersion;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Models\LeaveYearOpening;
use App\Modules\Leave\Queries\LeaveBalances;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Modules\Leave\Support\LeaveDays;
use App\Modules\Leave\Support\LeaveYear;
use App\Modules\People\Models\Staff;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;

/**
 * Adds days to, or takes days from, a staff member's leave type in a leave year by hand, with a note (plan L2): opening
 * balances at go-live (T21), or a correction. `days` is not 0, a multiple of 0.5, from -366 to 366
 * (`leave.adjust.days_invalid`); the note is required, at most 200 characters (`leave.adjust.note_required`). The year is
 * the current leave year, or the one before during the first 30 days of the current one (owner decision D27: days
 * recorded late, such as sickness on the last days of December); any other is `year` `leave.adjust.year_closed`. The
 * year must be opened for that person and type (`leave.adjust.not_opened`), neither the person nor the type archived
 * (`leave.adjust.staff_archived`, `leave.type_unavailable`: T137), and days taken away may not leave fewer than their
 * waiting requests hold (`leave.adjust.below_waiting`; days added always go, T136).
 *
 * The year before, once closed for them (the current year opened), is counted again as if the days had been there
 * when it closed (recount()): it still ends at its waiting days (T19), and the new year gains or loses only what its
 * carry forward changes by.
 *
 * Under the start month held (LeavePolicies::holdStartMonth) and then the staff row lock, the order of every writer of
 * leave, so the balance it checks is the one it changes. The ledger line is the record (who, when, the note). Needs
 * leave.balance.adjust.
 */
final readonly class AdjustLeaveBalance
{
    public const int MAX_NOTE = 200;

    public const float MAX_DAYS = 366.0;

    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private LeaveLedgerWriter $writer,
        private LeavePolicies $policies,
        private LeaveBalances $balances,
    ) {}

    /** @param  int|null  $year  the leave year adjusted; null for the current one */
    public function handle(Staff $staff, LeaveType $type, float $days, string $note, ?int $year = null): void
    {
        $this->current->require();
        AccessContext::require(LeavePermission::BALANCE_ADJUST);

        if ($days === 0.0 || abs($days) > self::MAX_DAYS || fmod($days * 2, 1.0) !== 0.0) {
            throw new FieldError('days', 'leave.adjust.days_invalid');
        }
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > self::MAX_NOTE) {
            throw new FieldError('note', 'leave.adjust.note_required');
        }

        Transactions::run(function () use ($staff, $type, $days, $note, $year): void {
            // The start month first, held still, then the person (the lock order of every writer of leave).
            $month = $this->policies->holdStartMonth();
            $today = $this->clock->today();
            $current = LeaveYear::containing($today, $month);
            $year ??= $current;
            if ($year !== $current && $year !== LeavePolicies::lateYearOn($today, $month)) {
                // The year reads the same as a number: the cast is for the type checker (mutant ignored).
                throw new FieldError('year', 'leave.adjust.year_closed', ['year' => (string) $year]); // @pest-mutate-ignore: RemoveStringCast
            }

            // The person and the type as they are now, under the person's lock: neither may be archived (T137).
            if ($this->writer->lock($staff->id)->archived_at !== null) {
                throw new FieldError('staff', 'leave.adjust.staff_archived');
            }
            if (! LeaveType::query()->whereKey($type->id)->whereNull('archived_at')->exists()) {
                throw new FieldError('type', 'leave.type_unavailable');
            }

            if (! $this->policies->isOpenedFor($staff->id, $type->id, $year)) {
                throw new FieldError('days', 'leave.adjust.not_opened');
            }

            // The year before, closed for them already: its close counted again.
            $closing = LeaveYearOpening::query()->where('staff_id', $staff->id)->where('leave_type_id', $type->id)->where('leave_year', $year + 1)->first();
            if ($closing !== null) {
                $this->recount($closing, $type, $days, $note);

                return;
            }

            $balance = $this->balances->one($staff->id, $type->id, $year);
            // Only taking days away can leave too few for the waiting requests; a correction upwards always goes (T136).
            // $days is never 0 here (refused above), so `<= 0` would say the same: that mutant is ignored.
            $takesAway = $days < 0; // @pest-mutate-ignore: SmallerToSmallerOrEqual
            if ($takesAway && $balance->balance + $days < $balance->waiting) {
                throw new FieldError('days', 'leave.adjust.below_waiting');
            }

            $this->writer->adjust($staff->id, $type, $year, $days, $note);
        });
    }

    /**
     * $days recorded against the year $closing closed, and that close counted again (D27). What was free then is what
     * it carried and lapsed (a close frees the balance less its waiting days, never below 0, and no Action leaves a
     * balance below its waiting days). With $days added it must not fall below 0 (`leave.adjust.closed_year_short`);
     * then it is carried up to the cap of the policy that close used, when that policy carries and the year holds no
     * return lapse (D30), and the rest lapses. So days taken come first out of what lapsed, then out of what was
     * carried, and a carry taken back may not leave the new year below its own waiting days
     * (`leave.adjust.carried_used`). Runs under the caller's staff row lock.
     */
    private function recount(LeaveYearOpening $closing, LeaveType $type, float $days, string $note): void
    {
        $year = $closing->leave_year - 1;
        // The sum comes back as numeric text (or 0 with no line); negating it gives the same number with or without the
        // cast, which is for the type checker (mutant ignored).
        $closed = fn (LedgerKind $kind): float => -(float) LeaveLedgerLine::query() // @pest-mutate-ignore: RemoveDoubleCast
            ->where('opening_id', $closing->id)->where('leave_year', $year)->where('kind', $kind)->sum('days');
        $carried = $closed(LedgerKind::CarryForward);
        $lapsed = $closed(LedgerKind::Lapse);

        $free = $carried + $lapsed + $days;
        if ($free < 0) {
            throw new FieldError('days', 'leave.adjust.closed_year_short', [
                'days' => LeaveDays::label($carried + $lapsed),
                'year' => (string) $year, // @pest-mutate-ignore: RemoveStringCast
            ]);
        }

        $policy = LeavePolicyVersion::query()->findOrFail($closing->policy_version_id);
        // A year they came back to after a year or more away carries nothing, as at its close (D30, review I2).
        $carries = $policy->carries_forward && ! $this->policies->lapsedOnReturn($closing->staff_id, $type->id, $year);
        $carry = $carries ? min($free, $policy->carry_forward_cap ?? $free) : 0.0;
        $moreCarried = $carry - $carried;
        if ($moreCarried < 0) {
            $next = $this->balances->one($closing->staff_id, $type->id, $closing->leave_year);
            if ($next->balance + $moreCarried < $next->waiting) {
                throw new FieldError('days', 'leave.adjust.carried_used', ['year' => (string) $closing->leave_year]); // @pest-mutate-ignore: RemoveStringCast
            }
        }

        $this->writer->adjust($closing->staff_id, $type, $year, $days, $note);
        if ($moreCarried !== 0.0) {
            $this->writer->recountCarry($closing, $moreCarried, $note);
        }
        $moreLapsed = $free - $carry - $lapsed;
        if ($moreLapsed !== 0.0) {
            $this->writer->recountLapse($closing, $moreLapsed, $note);
        }
    }
}
