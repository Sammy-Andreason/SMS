<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\Input\ChargeFacts;
use App\Modules\Fees\Calculation\Input\InForceAllocation;
use App\Modules\Fees\CancellationStepKind;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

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
 * A charge whose later months are all paid, or already cancelled, gives nothing. Each answer carries the settlement's
 * mark: the first month it takes (review I3).
 *
 * reissue(): a charge charged again for a re-admitted student (O14) once the settlement's cancellations are reversed:
 * the months away (from $awayFrom to the month before $back, when the settlement began before the return) cancelled
 * again by amount, their share of the gross, within what is owed (review I4: they are never owed again); and each
 * concession as it was issued on the charge (review M9: not as the concession is now) written again on the part
 * kept, its share by gross, within what is owed (D13). The concessions in force are reversed first. Nothing when the
 * charge is already as that would make it.
 */
final class LeaverSettlement
{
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
            : CancellationPlan::uncancelled($charge)->plus(self::awayBefore($charge, $months[$k]))->minusAllowingNegative($charge->amount->allocate([$k, $count - $k])[0])->min(CancellationPlan::open($charge))->max(Money::zero());
    }

    /**
     * What a re-issue cancelled of the months away before $month (`leaving_to` before it): those months lie among the
     * months kept, so they do not count against the later months (re-review N5: left, came back, left again).
     */
    private static function awayBefore(ChargeFacts $charge, CarbonImmutable $month): Money
    {
        $away = Money::zero();
        foreach ($charge->adjustments as $adjustment) {
            if ($adjustment->leavingTo !== null && $adjustment->leavingTo->lessThan($month)) {
                $away = $away->plus($adjustment->amount);
            }
        }

        return $away;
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

    /**
     * @param  array<array-key, Money>  $issued  each concession's amount as it was issued on the charge, by concession id
     * @return list<CancellationStep> the concessions to reverse, the months away to cancel, the concessions to write
     */
    public static function reissue(ChargeFacts $charge, array $issued, ?CarbonImmutable $awayFrom, CarbonImmutable $back): array
    {
        if ($charge->coversFrom === null || $charge->coversTo === null) {
            return [];
        }
        $months = MonthRange::monthsBetween($charge->coversFrom, $charge->coversTo);
        $before = $awayFrom === null ? count($months) : count(array_filter($months, fn (CarbonImmutable $month): bool => $month->lessThan($awayFrom)));
        $away = $awayFrom === null ? 0 : count(array_filter($months, fn (CarbonImmutable $month): bool => ! $month->lessThan($awayFrom) && $month->lessThan($back)));
        $room = CancellationPlan::open($charge)->minus(self::paid($charge));
        $cancel = $charge->amount->allocate([$before, $away, count($months) - $before - $away])[1]->min($room);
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

        $steps = $reverse;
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
        return Money::sum(array_map(fn (InForceAllocation $allocation): Money => $allocation->amount, $charge->allocations));
    }

    /** What is left on the charge as it is: its amount less its adjustments in force (what is owed plus what is paid). */
    private static function left(ChargeFacts $charge): Money
    {
        $left = $charge->amount;
        foreach ($charge->adjustments as $adjustment) {
            $left = $left->minus($adjustment->amount);
        }

        return $left;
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
