<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\Calculation\LeaverSettlement;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeChargeReissue;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Queries\ChargeFactsReader;
use App\Modules\Fees\Queries\LeaverCharges;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;

/**
 * Charges a re-admitted student again from the month they came back, $back (O14, design 4.3; T1: a cancelled month is
 * never generated again, so it comes back by a reversing adjustment). fees.charge.adjust, with a reason.
 *
 * Every settlement's cancellation in force on the fee enrolment's charges that reaches $back or later
 * (Queries\LeaverCharges::reissuable(): `leaving_from` set, review I3) is reversed, whole (ReverseAdjustment: the P4
 * mirrored under `reversed`), today. Then each such charge is put as a return makes it (LeaverSettlement::reissue(),
 * through CancelCharge::rework()): when the settlement began before $back, the months away (from its first month to
 * the month before $back: the settlement's marks start after the month the leaver was charged through under the rule
 * in force when it was settled, the half-year's end under `half_year`, so a return inside that half-year has none
 * away; a rule changed since does not move them, pilot plan F3.2, R208) are cancelled again by amount, marked as months away (`leaving_to`), so they are not owed
 * again (ruling I4: the review's, made for the owner: no overbilling by default) within what the settlement's marks
 * took (seed 252, ruling M1: when money paid then was voided or released since, part of them stays owed; the Away
 * list offers none of it, owner decision D1, and accounts may cancel more by hand), and each concession is written again
 * as it was issued on the charge, by share of what is kept (D13, review M9). That cancellation of the months away
 * needs no request of its own: it is part of the cancellation the principal approved (when one was asked), never more
 * than it and releasing nothing paid, so design 6.3's "part paid or past its issue month" is the approved request's,
 * already met (a plan discount in force is taken back and never written again; afterwards SettlePlanDiscount makes
 * each charge's discount right today, so one the re-issue left as it was before the leaving earns it again, R181).
 * Each such charge is recorded as dealt with for $back (FeeChargeReissue, owner decision D1, D1 review
 * I1), whatever was cancelled again, even nothing (the settlement began at or after the return, or nothing was left to
 * cancel): the Away list never offers it for that return. Its other charges in the months away are not recorded: money
 * paid on them and released to advance later still counts as paid there (fees F1, ChargeFactsReader), and a payment
 * voided later leaves them owed and offered. `fees.leaver.reissued` (subject the fee enrolment). Returns
 * how many cancellations were reversed.
 *
 * Refused: a blank reason (`reason`, `fees.reissue.reason_required`); $back not a first of month
 * (`from_month`, `fees.reissue.month_invalid`); the enrolment not active (`enrolment`, `fees.reissue.not_active`: the
 * student is not back), read under the locks (review M3); nothing to re-issue from that month, found under the locks,
 * so a second click re-issues nothing twice (`from_month`, `fees.reissue.nothing`; asked before the return month,
 * which is worked out from the marks a re-issue reverses: L3 fix round 3); $back not the month the student came back,
 * as worked out under the locks (LeaverCharges::returnMonth(), re-review N6: `from_month`, `fees.reissue.not_the_return`).
 *
 * A settlement made for a leaving day recorded in advance and then cancelled (the student stays; no placement ever
 * ended) is undone whole instead, whatever $back is, and also when the enrolment was completed since: unsettle().
 *
 * Lock order (design 5.5): CancelCharge::lockForSettlement() (the student FOR KEY SHARE, the People enrolment FOR
 * SHARE, every fee enrolment FOR UPDATE), today's month, then the journal numbers. Nothing paid is released, so no
 * payment row is locked.
 */
final readonly class ReissueCancelledMonths
{
    public const string AUDIT = 'fees.leaver.reissued';

    public const string UNSETTLED_AUDIT = 'fees.leaver.unsettled';

    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private Periods $periods,
        private ReverseAdjustment $reverse,
        private CancelCharge $cancel,
        private AuditWriter $audit,
        private SettlePlanDiscount $discounts,
    ) {}

    /**
     * Undoes the settlement made for a leaving day $enrolment's student neither left on nor is leaving on
     * (LeaverCharges::stale(): a day recorded in advance, then changed or cancelled): each such cancellation in force
     * is reversed, whole, today, so its months are owed again; each charge's concessions are written again as they
     * were issued, by share of what is kept (as a re-issue with no months away), and its plan discount is made right
     * today (SettlePlanDiscount). Nothing paid moves. `fees.leaver.unsettled` (subject the fee enrolment). Returns
     * how many cancellations were reversed; none, and nothing written, when there is no such settlement.
     *
     * For handle() (a student who stays: the Re-admitted list) and SettleLeaver (one who is still leaving, on
     * another day: undone, then settled for that day), inside their transaction, with $enrolment as
     * CancelCharge::lockForSettlement() returned it and their permission checked.
     */
    public function unsettle(FeeEnrolment $fe, Enrolment $enrolment, string $reason, string $userId): int
    {
        Transactions::requireTransaction('ReissueCancelledMonths::unsettle()');
        $marks = LeaverCharges::stale($enrolment);
        if ($marks->isEmpty()) {
            return 0;
        }

        $today = CalendarDay::of($this->clock->today());
        $this->periods->lockOpen($today);
        $this->reverse->all(array_values($marks->all()), $today, $reason, $userId);

        $chargeIds = array_values(array_unique($marks->map(fn (FeeChargeAdjustment $mark): string => $mark->fee_charge_id)->all()));
        foreach (FeeCharge::query()->whereIn('id', $chargeIds)->with('head')->orderBy('covers_from')->orderBy('id')->get() as $charge) {
            $reversed = Money::sum($marks->where('fee_charge_id', $charge->id)->map(fn (FeeChargeAdjustment $mark): Money => $mark->amount)->values()->all());
            $steps = LeaverSettlement::reissue(ChargeFactsReader::facts($charge), ChargeFactsReader::issuedConcessions($charge), null, $today->startOfMonth(), $reversed);
            $this->cancel->rework($charge, $steps, $reason, $userId, null, $reversed);
        }
        $this->discounts->handle($chargeIds, $today, $userId);

        $this->audit->record(self::UNSETTLED_AUDIT, $fe, after: [
            'left_on' => array_values(array_unique($marks->map(fn (FeeChargeAdjustment $mark): string => (string) $mark->left_on?->toDateString())->all())),
            'reversed' => $marks->count(),
        ], reason: $reason);

        return $marks->count();
    }

    public function handle(FeeEnrolment $fe, CarbonImmutable $back, string $reason): int
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::CHARGE_ADJUST)->userId;
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'fees.reissue.reason_required'));
        $back = CalendarDay::of($back);
        if ($back->day !== 1) {
            throw new FieldError('from_month', 'fees.reissue.month_invalid');
        }

        return Transactions::run(function () use ($fe, $back, $reason, $userId): int {
            $enrolment = CancelCharge::lockForSettlement(Enrolment::query()->findOrFail($fe->enrolment_id));
            // A settlement made for a leaving day that was cancelled or changed is undone first, whole, whatever month
            // was asked: the student never left on that day, so there is no return month and there are no months away.
            // Also for an enrolment completed since (the student was promoted before accounts got to it: whole-feature
            // review I2): the year's months are still owed.
            $undone = in_array($enrolment->status, [EnrolmentStatus::Active, EnrolmentStatus::Completed], true) ? $this->unsettle($fe, $enrolment, $reason, $userId) : 0;
            if ($undone > 0) {
                return $undone;
            }
            if ($enrolment->status !== EnrolmentStatus::Active) {
                throw new FieldError('enrolment', 'fees.reissue.not_active');
            }
            // Nothing left to re-issue first: the return month below is worked out from the settlement's marks in force,
            // which a re-issue reverses, so a second click would otherwise be told the month is not the return (L3 fix
            // round 3, seed 24). With nothing to reverse, nothing is cancelled either, so no month is checked.
            $marks = LeaverCharges::reissuable($enrolment->id, $back)->orderBy('fee_charge_adjustments.id')->get();
            if ($marks->isEmpty()) {
                throw new FieldError('from_month', 'fees.reissue.nothing');
            }
            // The month of return is worked out here, under the locks (re-review N6): a wrong month from the caller
            // would cancel months away the student did not have.
            $returned = LeaverCharges::returnMonth($enrolment->placements()->get(), LeaverCharges::leftOn($enrolment->id));
            if ($returned === null || ! $returned->equalTo($back)) {
                throw new FieldError('from_month', 'fees.reissue.not_the_return');
            }

            $today = CalendarDay::of($this->clock->today());
            $this->periods->lockOpen($today);
            $this->reverse->all(array_values($marks->all()), $today, $reason, $userId);

            $away = 0;
            foreach (FeeCharge::query()->whereIn('id', $marks->pluck('fee_charge_id'))->with('head')->orderBy('covers_from')->orderBy('id')->get() as $charge) {
                $first = $marks->where('fee_charge_id', $charge->id)->map(fn (FeeChargeAdjustment $mark): CarbonImmutable => CalendarDay::of($mark->leaving_from ?? $back))->min();
                $awayFrom = $first instanceof CarbonImmutable && $first->lessThan($back) ? $first : null;
                $reversed = Money::sum($marks->where('fee_charge_id', $charge->id)->map(fn (FeeChargeAdjustment $mark): Money => $mark->amount)->values()->all());
                $steps = LeaverSettlement::reissue(ChargeFactsReader::facts($charge), ChargeFactsReader::issuedConcessions($charge), $awayFrom, $back, $reversed);
                $this->cancel->rework($charge, $steps, $reason, $userId, $awayFrom === null ? null : [$awayFrom, $back->subMonth()], $reversed);
                // Whatever it cancelled, even nothing (D1 review I1), the re-issue dealt with this charge for this return.
                FeeChargeReissue::query()->firstOrCreate(['fee_charge_id' => $charge->id, 'back_month' => $back->toDateString()]);
                $away += $awayFrom === null ? 0 : 1;
            }
            // The settlement's cancellations reversed, a charge the re-issue cancelled nothing of again has its offer live
            // once more: its plan discount made right today (pilot plan F2.3, R181), never written in the steps above.
            $this->discounts->handle(array_values(array_unique($marks->map(fn (FeeChargeAdjustment $mark): string => $mark->fee_charge_id)->all())), $today, $userId);

            $this->audit->record(self::AUDIT, $fe, after: ['from_month' => $back->toDateString(), 'reversed' => $marks->count(), 'away' => $away], reason: $reason);

            return $marks->count();
        });
    }
}
