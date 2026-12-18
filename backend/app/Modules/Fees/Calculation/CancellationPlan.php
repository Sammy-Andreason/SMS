<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\Input\ChargeFacts;
use App\Modules\Fees\Calculation\Input\FeeConcessionFacts;
use App\Modules\Fees\Calculation\Input\InForceAdjustment;
use App\Modules\Fees\Calculation\Input\InForceAllocation;
use App\Modules\Fees\CancellationStepKind;
use App\Modules\Fees\ConcessionMethod;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * How a charge is cancelled, step by step (design 4.4 notes, the worked example: charge 100, concession 20), pure.
 *
 * What is cancelled is a gross amount: the whole of what is not already cancelled or written off (open()), a given
 * amount of it, or the gross of the months from a month to the charge's last (its share of the charge by months,
 * Money::allocate: a chhetrum over stays with the months kept). The steps, in order, each leaving the charge within
 * its amount, so the database's check holds at every one of them:
 *
 * 1. release allocations, in the order given (newest first), while more stays paid than the part kept will owe;
 * 2. reverse every concession adjustment in force, then a plan discount in force (pilot plan F2.3: the cancellation
 *    ends the offer, R31, so the discount is taken back and never written again; the part kept is charged in full);
 * 3. cancel the gross;
 * 4. write each concession again for the part kept: as generation would write it on a charge of that part
 *    (ExpectedCharge::withConcessions: the months kept, and the gross kept, which is the amount less every
 *    cancellation in force and this one: write-offs stay in it, the fee was earned), but never less than the part
 *    kept's share of what was written for the charge (by months for a fixed amount a month, by gross for a percent:
 *    D13, a charge issued keeps its concession), never more than it was, and in all never more than the part kept
 *    that is not written off;
 * 5. put the money released back on the charge, in the order released, up to what it still owes (D22: fees paid are
 *    not refunded; a release is whole, so a part cancellation would otherwise leave the months kept owing while
 *    their money sat in advance).
 *
 * A charge already part cancelled is not cancelled again by month (review C1): the months a cancellation took are
 * not stored, so its months could not be priced; an amount, or all that is left, still can be.
 *
 * A charge may be cancelled at once while nothing is paid on it in its issue month; otherwise the principal approves
 * (design 6.3: needsApproval()).
 *
 * By share ($byShare, a leaver's settlement by amount, C11 fix round 1): each concession written again is the part
 * kept's share of what was written, by gross, and nothing else (not as generation would write it on the part kept):
 * a settlement by amount takes part of a month, which generation cannot price, and a month's share of a fixed
 * concession is its share of the gross since every month is priced alike.
 */
final class CancellationPlan
{
    /**
     * @return list<CancellationStep>
     */
    public static function for(ChargeFacts $charge, ?Money $amount, ?CarbonImmutable $fromMonth, bool $byShare = false): array
    {
        $cancel = self::gross($charge, $amount, $fromMonth);
        $open = self::open($charge);
        if (! $cancel->isPositive() || $cancel->compare($open) > 0) {
            throw new InvalidArgumentException('A cancellation takes more than nothing and no more than is not already cancelled or written off.');
        }

        // A list for its type only: concessions() walks it with foreach, so its keys are never read (C16 fix round 1).
        $concessions = array_values(array_filter($charge->adjustments, fn (InForceAdjustment $adjustment): bool => $adjustment->kind === AdjustmentKind::Concession)); // @pest-mutate-ignore: UnwrapArrayValues
        $left = $open->minus($cancel);
        $kept = self::uncancelled($charge)->minus($cancel);
        $concede = self::concessions($charge, $concessions, $kept, $cancel, $fromMonth, $left, $byShare);
        foreach ($concede as $step) {
            $left = $left->minus($step->amount);
        }
        [$releases, $putBack] = self::releases($charge, $left);

        return [
            ...$releases,
            ...array_map(fn (InForceAdjustment $adjustment): CancellationStep => new CancellationStep(CancellationStepKind::ReverseConcession, $adjustment->id, $adjustment->amount), $concessions),
            ...self::discounts($charge),
            new CancellationStep(CancellationStepKind::Cancel, null, $cancel),
            ...$concede,
            ...$putBack,
        ];
    }

    /**
     * The steps of a request as decided: the gross is $amount, or, for one of the months from $monthsFrom, their
     * share, which must still be $amount. Refused (InvalidArgumentException) when it no longer fits the charge.
     *
     * @return list<CancellationStep>
     */
    public static function forRequest(ChargeFacts $charge, Money $amount, ?CarbonImmutable $monthsFrom, bool $byShare = false): array
    {
        $steps = self::for($charge, $monthsFrom === null ? $amount : null, $monthsFrom, $byShare);
        foreach ($steps as $step) {
            if ($step->kind === CancellationStepKind::Cancel && ! $step->amount->equals($amount)) {
                throw new InvalidArgumentException('The months asked for no longer price as the amount asked.');
            }
        }

        return $steps;
    }

    /**
     * The reversal of each plan discount in force on the charge (pilot plan F2.3), a step of its own kind.
     *
     * @return list<CancellationStep>
     */
    public static function discounts(ChargeFacts $charge): array
    {
        return array_values(array_map(fn (InForceAdjustment $adjustment): CancellationStep => new CancellationStep(CancellationStepKind::ReverseDiscount, $adjustment->id, $adjustment->amount),
            array_filter($charge->adjustments, fn (InForceAdjustment $adjustment): bool => $adjustment->kind === AdjustmentKind::PlanDiscount)));
    }

    /** What of the charge is not already cancelled or written off: its amount less those adjustments in force. */
    public static function open(ChargeFacts $charge): Money
    {
        return self::less($charge, false);
    }

    /** Whether a cancellation of the charge is in force (it is part cancelled, or all). */
    public static function partCancelled(ChargeFacts $charge): bool
    {
        return self::uncancelled($charge)->compare($charge->amount) < 0;
    }

    /**
     * The gross a cancellation takes: $amount when given; the share of the months from $fromMonth to the last when
     * that is given (all that is open from the charge's first month or before); else all that is open. A charge with
     * no months has none to drop, and one part cancelled already is not priced by month again.
     */
    public static function gross(ChargeFacts $charge, ?Money $amount, ?CarbonImmutable $fromMonth): Money
    {
        if ($amount !== null) {
            return $amount;
        }
        if ($fromMonth === null) {
            return self::open($charge);
        }
        if ($charge->months === null || $charge->coversFrom === null || $charge->coversTo === null) {
            throw new InvalidArgumentException('A charge with no months has none to cancel from a month.');
        }
        if (self::partCancelled($charge)) {
            throw new InvalidArgumentException('A charge part cancelled already is not cancelled by month again.');
        }

        $dropped = count(MonthRange::monthsBetween(CalendarDay::of($fromMonth), $charge->coversTo));
        $kept = $charge->months - $dropped;
        if ($kept < 1) {
            return self::open($charge);
        }

        return $charge->amount->allocate([$kept, $dropped])[1];
    }

    /**
     * Whether cancelling the charge waits for the principal (design 6.3): something is paid on it (an allocation in
     * force), or today is past its issue month.
     */
    public static function needsApproval(ChargeFacts $charge, CarbonImmutable $today): bool
    {
        return $charge->allocations !== [] || CalendarDay::of($today)->startOfMonth()->greaterThan($charge->issuedOn->startOfMonth());
    }

    /** The charge's amount less its cancellations in force (write-offs and concessions stay in it). */
    public static function uncancelled(ChargeFacts $charge): Money
    {
        return self::less($charge, true);
    }

    /** The charge's amount less its cancellations in force, and, unless $cancellationsOnly, its write-offs too. */
    private static function less(ChargeFacts $charge, bool $cancellationsOnly): Money
    {
        $left = $charge->amount;
        foreach ($charge->adjustments as $adjustment) {
            if ($adjustment->kind === AdjustmentKind::Cancellation || (! $cancellationsOnly && $adjustment->kind === AdjustmentKind::WriteOff)) {
                $left = $left->minus($adjustment->amount);
            }
        }

        return $left;
    }

    /**
     * The allocations to release, in the order given, until what stays paid is within $room; then those released put
     * back, in that order, until the charge owes nothing.
     *
     * @return array{list<CancellationStep>, list<CancellationStep>}
     */
    private static function releases(ChargeFacts $charge, Money $room): array
    {
        $paid = Money::sum(array_map(fn (InForceAllocation $allocation): Money => $allocation->amount, $charge->allocations));
        $released = [];
        foreach ($charge->allocations as $allocation) {
            // Once within the room it stays so (nothing more is released), so going on would release nothing more
            // either (C16 fix round 1): break only stops early.
            if ($paid->compare($room) <= 0) {
                break; // @pest-mutate-ignore: BreakToContinue
            }
            $released[] = new CancellationStep(CancellationStepKind::Release, $allocation->id, $allocation->amount);
            $paid = $paid->minus($allocation->amount);
        }

        $owing = $room->minus($paid);
        $putBack = [];
        foreach ($released as $release) {
            // Once nothing is owed it stays so (owing only falls), so going on would put nothing back either: break
            // only stops early.
            if (! $owing->isPositive()) {
                break; // @pest-mutate-ignore: BreakToContinue
            }
            $amount = $release->amount->min($owing);
            $putBack[] = new CancellationStep(CancellationStepKind::PutBack, $release->id, $amount);
            $owing = $owing->minus($amount);
        }

        return [$released, $putBack];
    }

    /**
     * Each concession of $concessions (in the order made) written again on the part kept: $kept of the gross after
     * $cancel, and the months before $fromMonth when given. As generation would write it, but never less than the
     * part kept's share of what was written, never more than that was, and, in all, within $room.
     *
     * @param  list<InForceAdjustment>  $concessions
     * @return list<CancellationStep>
     */
    private static function concessions(ChargeFacts $charge, array $concessions, Money $kept, Money $cancel, ?CarbonImmutable $fromMonth, Money $room, bool $byShare): array
    {
        if (! $kept->isPositive()) {
            return [];
        }

        $was = [];
        foreach ($concessions as $adjustment) {
            // As a key, null and '' are one, and a numeric id is a number either way (C16 fix round 1: equivalent).
            $id = (string) $adjustment->concessionId; // @pest-mutate-ignore: RemoveStringCast
            $was[$id] = ($was[$id] ?? Money::zero())->plus($adjustment->amount);
        }

        $keptMonths = null;
        $generated = [];
        if ($charge->coversFrom !== null && $charge->coversTo !== null) {
            $coversTo = $fromMonth === null ? $charge->coversTo : min($charge->coversTo, CalendarDay::of($fromMonth)->subDay());
            $keptMonths = $charge->months === null ? null : count(MonthRange::monthsBetween($charge->coversFrom, $coversTo));
            $part = new ExpectedCharge($charge->headId, $charge->basis, $charge->coversFrom, $coversTo, $keptMonths, null, null, $kept, $kept, $charge->issuedOn, $charge->issuedOn);
            // A list for its type only: withConcessions() walks it with foreach, so its keys are never read.
            $facts = array_values(array_filter(array_map(fn (string $id): ?FeeConcessionFacts => $charge->concessions[$id] ?? null, array_keys($was)))); // @pest-mutate-ignore: UnwrapArrayValues
            foreach ($part->withConcessions($facts, $charge->rounding)->concessions as $concession) {
                $generated[$concession->concessionId] = $concession->amount;
            }
        }

        $steps = [];
        foreach ($was as $id => $written) {
            $byGross = $written->allocate([$kept->chhetrum, $cancel->chhetrum])[0];
            $share = ($charge->concessions[$id] ?? null)?->method === ConcessionMethod::FixedPerMonth && $keptMonths !== null
                ? $written->allocate([$keptMonths, $charge->months - $keptMonths])[0]
                : $byGross;
            $amount = ($byShare ? $byGross : ($generated[$id] ?? Money::zero())->max($share)->min($written))->min($room);
            if ($amount->isPositive()) {
                $steps[] = new CancellationStep(CancellationStepKind::Concede, (string) $id, $amount);
                $room = $room->minus($amount);
            }
        }

        return $steps;
    }
}
