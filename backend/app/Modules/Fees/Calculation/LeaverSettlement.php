<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\Input\ChargeFacts;
use App\Modules\Fees\Calculation\Input\InForceAdjustment;
use App\Modules\Fees\Calculation\Input\InstalmentFacts;
use App\Modules\Fees\CancellationStepKind;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\LeaverChargedThrough;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;

/**
 * A leaver's charges settled (D22, design 4.3), pure: a student is charged up to and including the month they leave,
 * and the unpaid part of what covers later months is cancelled; fees paid are not refunded, so nothing paid moves.
 *
 * forCharge() (and for(), over several): of a charge that covers months (a plan charge, or an ad hoc one with a cover,
 * C9 M5; a once charge, per year or on admission, is charged in full and has no months to leave, D21, so it is never
 * read), the months after the leaving month are cancelled from the first one whose cancellation releases nothing paid
 * (CancellationPlan: what stays, its concessions written again, still covers what is paid). A month before it that is
 * paid only in part has its unpaid part cancelled too, by amount (review I5): the share of that month's gross its
 * unpaid share of the month's net is, with the concessions written again by share. Otherwise by month while the
 * charge counts its months and nothing of it is cancelled or written off, and by amount (the gross less the share of
 * the months kept, capped at what is open) when it cannot be: a corrected leaving month, a second run, an ad hoc cover.
 * A charge whose later months are all paid, or already cancelled, gives nothing; so does one whose plan discount in
 * force settles what the months kept leave (F2.3 review I2: paid in time less its discount, nothing is owed). Each answer carries the settlement's
 * mark: the first month it takes (review I3).
 *
 * reissue(): a charge charged again for a re-admitted student (O14) once the settlement's cancellations are reversed:
 * the months away (from $awayFrom to the month before $back, when the settlement began before the return) cancelled
 * again by amount, their share of the gross, within what is owed and within what the settlement's rule leaves on
 * the months from the first away (a cancellation of unknown months counts against the later months, as in
 * forCharge()), and within what the settlement's marks reversed took of the charge ($reversed: money paid when it
 * was settled and voided or released since does not widen it, seed 252), so never more than the settlement took
 * (review I4: not owed again, as far as that allows; when it does not, ruling M1, part of them stays owed, and
 * owner decision D1 (option C) has the Away list offer none of it: Queries\LeaverCharges::awayCharges() leaves out a
 * charge a re-issue dealt with for that return; the family owes what it owed before the return, and accounts may
 * cancel more by hand); and each
 * concession as it was issued on the charge (review M9: not as the concession is now) written again on the part
 * kept, its share by gross, within what is owed (D13). The concessions in force are reversed first. Nothing when the
 * charge is already as that would make it.
 *
 * away(): a student who left and came back before being settled (C11 M6: re-admitted, so no leaving day is left on
 * the enrolment): the months away (from $awayFrom to the month before $back) cancelled by amount, their share of the
 * gross, less what cancellations whose months are known already took of them (by month, a settlement's or Settle the
 * months away's mark, a price correction's), within what is owed (nothing paid moves, D22), counting as paid the money
 * paid on it and released to advance that the student still holds (fees F1, ChargeFacts::$releasedHeld: never
 * cancelled into credit, whatever the order of the release, the return and the re-issue), marked from the first
 * month away to the last. A charge a re-issue dealt with for that return is never asked (owner decision D1, option C:
 * Queries\LeaverCharges::awayCharges() leaves it out, by the re-issue's own record, FeeChargeReissue).
 */
final class LeaverSettlement
{
    /**
     * chargedThrough() of an enrolment's leaving day $leftOn (a date column's day), null while it has none. $halfYears
     * gives the year's half-years and is called only under the half-year rule, the one that reads them.
     *
     * @param  Closure(): list<array{from: CarbonImmutable, to: CarbonImmutable}>  $halfYears
     */
    public static function chargedThroughOf(?CarbonInterface $leftOn, LeaverChargedThrough $rule, Closure $halfYears): ?CarbonImmutable
    {
        return $leftOn === null ? null
            : self::chargedThrough(CarbonImmutable::parse($leftOn->toDateString()), $rule, $rule === LeaverChargedThrough::HalfYear ? $halfYears() : []);
    }

    /**
     * The day a leaver is charged through (pilot plan F3.1, R35): under the month rule the leaving day itself (D22:
     * the month it falls in is charged); under the half-year rule the last day of the half-year that holds it (its
     * first and last day included), or the leaving day itself when none holds it. What bounds money for a leaver is
     * this day's month; the day the student left stays on record (the settlement's mark).
     *
     * @param  list<array{from: CarbonImmutable, to: CarbonImmutable}>  $halfYears
     */
    public static function chargedThrough(CarbonImmutable $leftOn, LeaverChargedThrough $rule, array $halfYears): CarbonImmutable
    {
        $leftOn = CalendarDay::of($leftOn);
        if ($rule === LeaverChargedThrough::HalfYear) {
            foreach ($halfYears as $period) {
                $to = CalendarDay::of($period['to']);
                if (! $leftOn->lessThan(CalendarDay::of($period['from'])) && ! $leftOn->greaterThan($to)) {
                    return $to;
                }
            }
        }

        return $leftOn;
    }

    /**
     * The half-years of a year (R35): its half-yearly calendar rows, each from the first day of its first month to
     * the last day of its last (chargedThrough() reads them as calendar days), in the calendar's order.
     *
     * @param  list<InstalmentFacts>  $calendar
     * @return list<array{from: CarbonImmutable, to: CarbonImmutable}>
     */
    public static function halfYears(array $calendar): array
    {
        $periods = [];
        foreach ($calendar as $row) {
            if ($row->plan === FeePlan::HalfYearly) {
                $periods[] = ['from' => $row->coversFrom->startOfMonth(), 'to' => $row->coversTo->endOfMonth()];
            }
        }

        return $periods;
    }

    /**
     * @param  array<array-key, ChargeFacts>  $charges  by charge id (a numeric id is an integer key)
     * @return list<LeaverCancellation>
     */
    public static function for(CarbonImmutable $leftOn, array $charges): array
    {
        $cancellations = [];
        foreach ($charges as $id => $charge) {
            $cancellation = self::forCharge((string) $id, $charge, $leftOn);
            if ($cancellation !== null) {
                $cancellations[] = $cancellation;
            }
        }

        return $cancellations;
    }

    public static function forCharge(string $id, ChargeFacts $charge, CarbonImmutable $leftOn): ?LeaverCancellation
    {
        if ($charge->basis->isOnce() || $charge->coversFrom === null || $charge->coversTo === null) {
            return null;
        }
        $leaving = CalendarDay::of($leftOn)->startOfMonth();
        $months = MonthRange::monthsBetween($charge->coversFrom, $charge->coversTo);
        $kept = count(array_filter($months, fn (CarbonImmutable $month): bool => ! $month->greaterThan($leaving)));
        $byMonth = $charge->months !== null && CancellationPlan::open($charge)->equals($charge->amount);
        $paid = self::paid($charge);

        $k = $kept;
        while (self::roomFrom($charge, $months, $byMonth, $k)->compare($paid) < 0) {
            $k++;
        }
        $owed = self::roomFrom($charge, $months, $byMonth, $k)->minus($paid);
        if ($k === $kept || $owed->isZero()) {
            return self::at($id, $charge, $months, $byMonth, $k);
        }
        // The later months cannot all go and still cover what is paid. A plan discount in force settles the rest
        // (F2.3 review I2): nothing is owed, so nothing is cancelled and the discount stays.
        if (self::discounted($charge)->isPositive() && ! self::owedCountingDiscount($charge, $paid)->isPositive()) {
            return null;
        }

        // Month $k - 1 is paid in part: its unpaid share goes too, by amount.
        $month = self::roomFrom($charge, $months, $byMonth, $k)->minus(self::roomFrom($charge, $months, $byMonth, $k - 1));
        $part = self::cancelFrom($charge, $months, $byMonth, $k - 1)->minus(self::cancelFrom($charge, $months, $byMonth, $k))->allocate([$month->minus($owed)->chhetrum, $owed->chhetrum])[1];
        $amount = self::cancelFrom($charge, $months, $byMonth, $k)->plus($part);
        if (self::releases(CancellationPlan::for($charge, $amount, null, byShare: true))) {
            return self::at($id, $charge, $months, $byMonth, $k);
        }

        return new LeaverCancellation($id, $amount, null, $months[$k - 1]);
    }

    /**
     * The gross a settlement cancels from month $k of $months on (none from past the last): its months' share by
     * month, or by amount the gross less the share of the months kept, within what is open.
     *
     * @param  list<CarbonImmutable>  $months
     */
    private static function cancelFrom(ChargeFacts $charge, array $months, bool $byMonth, int $k): Money
    {
        $count = count($months);
        if ($k === $count) {
            return Money::zero();
        }

        return $byMonth
            ? CancellationPlan::gross($charge, null, $months[$k])
            : CancellationPlan::uncancelled($charge)->plus(self::takenBefore($charge, $months, $months[$k]))->minusAllowingNegative($charge->amount->allocate([$k, $count - $k])[0])->min(CancellationPlan::open($charge))->max(Money::zero());
    }

    /**
     * What the cancellations whose months are known took of the months before $month: those lie among the months
     * kept, so they do not count against the later months. A cancellation with a first month ($monthsFrom: by month,
     * or a cheaper price correction's, C11 re-review Q2) is spread evenly over its months, to `leaving_to` or the
     * charge's last month (a chhetrum over stays with its first months); one with only a last month before $month (a
     * re-issue's months away, re-review N5: left, came back, left again) took them all.
     *
     * @param  list<CarbonImmutable>  $months  the charge's
     */
    private static function takenBefore(ChargeFacts $charge, array $months, CarbonImmutable $month): Money
    {
        $taken = Money::zero();
        foreach ($charge->adjustments as $adjustment) {
            if ($adjustment->kind !== AdjustmentKind::Cancellation) {
                continue;
            }
            if ($adjustment->monthsFrom !== null) {
                $took = MonthRange::taken($months, $adjustment->monthsFrom, $adjustment->leavingTo);
                $before = count(array_filter($took, fn (CarbonImmutable $m): bool => $m->lessThan($month)));
                $taken = $before === 0 ? $taken : $taken->plus($adjustment->amount->allocate([$before, count($took) - $before])[0]);
            } elseif ($adjustment->leavingTo !== null && $adjustment->leavingTo->lessThan($month)) {
                $taken = $taken->plus($adjustment->amount);
            }
        }

        return $taken;
    }

    /**
     * What is left on the charge once cancelled from month $k (its concessions written again); all that is left when
     * nothing is cancelled from there. Past the last month, that covers what is paid.
     *
     * @param  list<CarbonImmutable>  $months
     */
    private static function roomFrom(ChargeFacts $charge, array $months, bool $byMonth, int $k): Money
    {
        $cancel = self::cancelFrom($charge, $months, $byMonth, $k);
        if (! $cancel->isPositive()) {
            return self::left($charge);
        }
        $steps = $byMonth ? CancellationPlan::for($charge, null, $months[$k]) : CancellationPlan::for($charge, $cancel, null, byShare: true);

        return CancellationPlan::open($charge)->minus($cancel)->minus(self::conceded($steps));
    }

    /**
     * The settlement from month $k on, or null when nothing is cancelled from there.
     *
     * @param  list<CarbonImmutable>  $months
     */
    private static function at(string $id, ChargeFacts $charge, array $months, bool $byMonth, int $k): ?LeaverCancellation
    {
        $cancel = self::cancelFrom($charge, $months, $byMonth, $k);

        return $cancel->isPositive() ? new LeaverCancellation($id, $byMonth ? null : $cancel, $byMonth ? $months[$k] : null, $months[$k]) : null;
    }

    public static function away(string $id, ChargeFacts $charge, CarbonImmutable $awayFrom, CarbonImmutable $back): ?LeaverCancellation
    {
        if ($charge->basis->isOnce() || $charge->coversFrom === null || $charge->coversTo === null) {
            return null;
        }
        $awayFrom = CalendarDay::of($awayFrom)->startOfMonth();
        $back = CalendarDay::of($back)->startOfMonth();
        $months = MonthRange::monthsBetween($charge->coversFrom, $charge->coversTo);
        $isAway = fn (CarbonImmutable $month): bool => ! $month->lessThan($awayFrom) && $month->lessThan($back);
        $away = array_values(array_filter($months, $isAway));
        // Equivalent without it (C16 fix round 1): no month away is a share of nothing, which fitting() refuses, and
        // no cancellation then takes any of them; the return only saves the work.
        if ($away === []) {
            return null; // @pest-mutate-ignore: RemoveEarlyReturn
        }
        $before = count(array_filter($months, fn (CarbonImmutable $month): bool => $month->lessThan($awayFrom)));
        $share = $charge->amount->allocate([$before, count($away), count($months) - $before - count($away)])[1];

        $taken = Money::zero();
        foreach ($charge->adjustments as $adjustment) {
            $from = $adjustment->monthsFrom ?? $adjustment->leavingFrom;
            if ($adjustment->kind !== AdjustmentKind::Cancellation || $from === null) {
                continue;
            }
            $took = MonthRange::taken($months, $from, $adjustment->leavingTo);
            $inside = count(array_filter($took, $isAway));
            $taken = $inside === 0 ? $taken : $taken->plus($adjustment->amount->allocate([$inside, count($took) - $inside])[0]);
        }
        // Money paid on it and released to advance, still held, counts as paid (fees F1): cancelling months it paid for
        // would leave it as credit, whatever the order of the release, the return and the re-issue.
        $cancel = self::fitting($charge, $share->minusAllowingNegative($taken)->min(CancellationPlan::open($charge)), self::paid($charge)->plus($charge->releasedHeld));

        return $cancel === null ? null : new LeaverCancellation($id, $cancel, null, $away[0], $away[count($away) - 1]);
    }

    /**
     * Of $cancel (gross, by amount), what fits within what is owed (C12 review I1, as forCharge() through roomFrom()):
     * what is left once it is cancelled and the concessions are written again by share on the part kept still covers
     * what is paid; so the whole, even when nothing is owed (a full scholarship's months away: they are cancelled, and
     * the concession with them, C16 fix round 2). When the whole does not fit, the share of it whose net is what is owed
     * now (one Money::allocate, as the month paid in part of review I5); null when nothing is owed then, or that does not
     * fit either (rounding). $paid is what counts as paid (away(): with what was released and is still held, fees F1).
     */
    private static function fitting(ChargeFacts $charge, Money $cancel, Money $paid): ?Money
    {
        if (! $cancel->isPositive()) {
            return null;
        }
        if (self::leftAfter($charge, $cancel)->compare($paid) >= 0) {
            return $cancel;
        }
        // Owed with a plan discount in force counted (F2.3 review I2): it settles the charge as money does, so a charge
        // paid less its discount owes nothing, and nothing is cancelled, asked or listed for it. Only when the months
        // can be cancelled whole (above) is the discount taken back with them (R31).
        $owed = self::owedCountingDiscount($charge, $paid);
        if (! $owed->isPositive()) {
            return null;
        }
        $part = $cancel->allocate([$owed->chhetrum, self::left($charge)->minus(self::leftAfter($charge, $cancel))->minus($owed)->chhetrum])[0];

        return self::leftAfter($charge, $part)->compare($paid) >= 0 ? $part : null;
    }

    /** What is left on the charge once $amount of its gross is cancelled and its concessions written again by share. */
    private static function leftAfter(ChargeFacts $charge, Money $amount): Money
    {
        return CancellationPlan::open($charge)->minus($amount)->minus(self::conceded(CancellationPlan::for($charge, $amount, null, byShare: true)));
    }

    /**
     * @param  array<array-key, Money>  $issued  each concession's amount as it was issued on the charge, by concession id
     * @param  Money  $reversed  what the settlement's marks the re-issue reversed took of the charge
     * @return list<CancellationStep> the concessions to reverse, the months away to cancel, the concessions to write
     */
    public static function reissue(ChargeFacts $charge, array $issued, ?CarbonImmutable $awayFrom, CarbonImmutable $back, Money $reversed): array
    {
        if ($charge->coversFrom === null || $charge->coversTo === null) {
            return [];
        }
        $months = MonthRange::monthsBetween($charge->coversFrom, $charge->coversTo);
        $before = $awayFrom === null ? count($months) : count(array_filter($months, fn (CarbonImmutable $month): bool => $month->lessThan($awayFrom)));
        $away = $awayFrom === null ? 0 : count(array_filter($months, fn (CarbonImmutable $month): bool => ! $month->lessThan($awayFrom) && $month->lessThan($back)));
        $room = CancellationPlan::open($charge)->minus(self::paid($charge));
        // Their share of the gross, but never more than the settlement's own rule leaves on the months from the first
        // away (cancelFrom() by amount): a cancellation whose months are unknown counts against the later months
        // there, so it does here, and the months away are never cancelled beyond what the settlement took (L3 fix). Nor
        // beyond what its marks did take, $reversed (seed 252): the settlement took only what was owed then, and money
        // paid then and voided or released since leaves more room now, but the principal approved no more.
        $cancel = $charge->amount->allocate([$before, $away, count($months) - $before - $away])[1]->min($room)->min(self::cancelFrom($charge, $months, false, $before))->min($reversed);
        $kept = CancellationPlan::uncancelled($charge)->minus($cancel);

        $inForce = [];
        $reverse = [];
        foreach ($charge->adjustments as $adjustment) {
            if ($adjustment->kind === AdjustmentKind::Concession) {
                // A concession adjustment always names its concession (the database's CHECK): the cast is the key's type only.
                $concessionId = (string) $adjustment->concessionId; // @pest-mutate-ignore: RemoveStringCast
                $inForce[$concessionId] = ($inForce[$concessionId] ?? Money::zero())->plus($adjustment->amount);
                $reverse[] = new CancellationStep(CancellationStepKind::ReverseConcession, $adjustment->id, $adjustment->amount);
            }
        }
        $targets = [];
        $same = ! $cancel->isPositive();
        foreach ($issued as $concessionId => $written) {
            $targets[$concessionId] = $written->allocate([$kept->chhetrum, $charge->amount->minus($kept)->chhetrum])[0];
            $same = $same && $targets[$concessionId]->equals($inForce[$concessionId] ?? Money::zero());
        }
        if ($same) {
            return [];
        }

        // A plan discount in force is taken back and never written again (pilot plan F2.3, R31).
        $steps = [...$reverse, ...CancellationPlan::discounts($charge)];
        if ($cancel->isPositive()) {
            $steps[] = new CancellationStep(CancellationStepKind::Cancel, null, $cancel);
            $room = $room->minus($cancel);
        }
        foreach ($targets as $concessionId => $target) {
            $amount = $target->min($room);
            if ($amount->isPositive()) {
                $steps[] = new CancellationStep(CancellationStepKind::Concede, (string) $concessionId, $amount);
                $room = $room->minus($amount);
            }
        }

        return $steps;
    }

    /** What is paid on the charge: its allocations in force. */
    private static function paid(ChargeFacts $charge): Money
    {
        return $charge->paid();
    }

    /**
     * What is left on the charge as it is: its amount less its adjustments in force (what is owed plus what is paid),
     * a plan discount in force left out (pilot plan F2.3, R182): any cancellation takes it back (CancellationPlan), so
     * a settlement sizes its cancellation without it, as open() and leftAfter() do. Whether anything is owed at all
     * counts the discount (fitting(), F2.3 review I2).
     */
    private static function left(ChargeFacts $charge): Money
    {
        $left = $charge->amount;
        foreach ($charge->adjustments as $adjustment) {
            if ($adjustment->kind !== AdjustmentKind::PlanDiscount) {
                $left = $left->minus($adjustment->amount);
            }
        }

        return $left;
    }

    /**
     * What is owed on the charge with a plan discount in force counted (F2.3 review I2): what is left less the discount
     * less $paid. The one statement of "owes nothing once the discount is counted" for forCharge() and fitting().
     */
    private static function owedCountingDiscount(ChargeFacts $charge, Money $paid): Money
    {
        return self::left($charge)->minusAllowingNegative(self::discounted($charge))->minusAllowingNegative($paid);
    }

    /** A plan discount in force on the charge (pilot plan F2.2), or nothing. */
    private static function discounted(ChargeFacts $charge): Money
    {
        return Money::sum(array_map(fn (InForceAdjustment $adjustment): Money => $adjustment->kind === AdjustmentKind::PlanDiscount ? $adjustment->amount : Money::zero(), $charge->adjustments));
    }

    /** @param  list<CancellationStep>  $steps */
    private static function conceded(array $steps): Money
    {
        return Money::sum(array_map(fn (CancellationStep $step): Money => $step->kind === CancellationStepKind::Concede ? $step->amount : Money::zero(), $steps));
    }

    /** @param  list<CancellationStep>  $steps */
    private static function releases(array $steps): bool
    {
        return array_filter($steps, fn (CancellationStep $step): bool => $step->kind === CancellationStepKind::Release) !== [];
    }
}
