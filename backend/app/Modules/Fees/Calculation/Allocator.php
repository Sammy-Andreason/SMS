<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * Which charges a student's money settles (design 3.8, D15, D16), pure. By default the open charges in order, oldest
 * due day first across all the student's years, then by the fee head's position (Tuition first), then by charge id,
 * each settled as far as the money goes. A split the clerk typed ($manual) is only checked: every charge named is one
 * of $open, named once, with an amount above nothing and no more than is open on it, and together no more than the
 * money. What is left either way is advance.
 *
 * What is open on a charge is OpenCharge::openFor() the day the money was received ($receivedOn; a held line's own
 * day for advance applied): its outstanding, or for money received in time on a live plan discount offer no more than
 * the net price less the in-time money already on it (pilot plan F2.2, R28). What in-time money cannot place is held
 * in advance, so the discount (SettlePlanDiscount, after the allocations are written) always has room.
 *
 * Refused on $field (`allocation` unless the caller names its own, as a payment's line): a charge that is not open for the student (`fees.payment.split_not_open`), named
 * twice (`fees.payment.split_twice`) or given nothing (`fees.payment.split_nothing`); more than a charge's outstanding
 * (`fees.payment.split_over_outstanding`); more than the money (`fees.payment.split_over_amount`).
 *
 * Advance applied later (applyAdvance, D16) settles the same way: each line of held advance in turn, the oldest
 * payment first, over what the lines before it left open. Between lines each charge carries what the line placed on
 * it, in-time money too, so a charge whose in-time money has reached its net price is closed for the rest of the pass
 * (review I3): the discount that fills the rest is given after the pass.
 */
final class Allocator
{
    /**
     * @param  list<OpenCharge>  $open
     * @param  list<array{chargeId: string, amount: Money}>|null  $manual
     */
    public static function allocate(Money $amount, array $open, CarbonImmutable $receivedOn, ?array $manual = null, string $field = 'allocation'): AllocationResult
    {
        return $manual === null ? self::byDefault($amount, $open, $receivedOn) : self::checked($amount, $open, $receivedOn, $manual, $field);
    }

    /**
     * A student's advance applied to their open charges (design 3.8, D16): the lines that hold it taken oldest first
     * (the day the payment was received, then the payment, then the line), each settling the open charges in the
     * default order as far as it goes, over what the lines before it left open. What no charge takes stays held.
     *
     * @param  list<HeldAdvance>  $held
     * @param  list<OpenCharge>  $open
     * @return list<array{lineId: string, chargeId: string, amount: Money}> in the order applied
     */
    public static function applyAdvance(array $held, array $open): array
    {
        usort($held, fn (HeldAdvance $a, HeldAdvance $b): int => [$a->receivedOn->toDateString(), $a->paymentId, $a->lineId] <=> [$b->receivedOn->toDateString(), $b->paymentId, $b->lineId]);

        $applied = [];
        foreach ($held as $line) {
            $settled = [];
            foreach (self::byDefault($line->held, $open, $line->receivedOn)->allocations as $allocation) {
                $applied[] = ['lineId' => $line->lineId, 'chargeId' => $allocation['chargeId'], 'amount' => $allocation['amount']];
                $settled[$allocation['chargeId']] = $allocation['amount'];
            }
            $open = array_map(fn (OpenCharge $charge): OpenCharge => isset($settled[$charge->chargeId])
                ? $charge->withPlaced($settled[$charge->chargeId], $line->receivedOn)
                : $charge, $open);
        }

        return $applied;
    }

    /**
     * $open in the order money is placed on it by default: by due day, then the head's position, then the charge
     * (older dues first). PlanDiscountOffers reads offers in the same order.
     *
     * @param  list<OpenCharge>  $open
     * @return list<OpenCharge>
     */
    public static function inOrder(array $open): array
    {
        usort($open, fn (OpenCharge $a, OpenCharge $b): int => [$a->dueOn->toDateString(), $a->headPosition, $a->chargeId] <=> [$b->dueOn->toDateString(), $b->headPosition, $b->chargeId]);

        return $open;
    }

    /** @param  list<OpenCharge>  $open */
    private static function byDefault(Money $amount, array $open, CarbonImmutable $receivedOn): AllocationResult
    {
        $open = self::inOrder($open);

        $allocations = [];
        $left = $amount;
        foreach ($open as $charge) {
            $settled = $left->min($charge->openFor($receivedOn));
            if ($settled->isPositive()) {
                $allocations[] = ['chargeId' => $charge->chargeId, 'amount' => $settled];
                $left = $left->minus($settled);
            }
        }

        return new AllocationResult($allocations, $left);
    }

    /**
     * @param  list<OpenCharge>  $open
     * @param  list<array{chargeId: string, amount: Money}>  $manual
     */
    private static function checked(Money $amount, array $open, CarbonImmutable $receivedOn, array $manual, string $field): AllocationResult
    {
        $outstanding = [];
        foreach ($open as $charge) {
            $outstanding[$charge->chargeId] = $charge->openFor($receivedOn);
        }

        $seen = [];
        foreach ($manual as $split) {
            $owed = $outstanding[$split['chargeId']] ?? throw new FieldError($field, 'fees.payment.split_not_open');
            if (isset($seen[$split['chargeId']])) {
                throw new FieldError($field, 'fees.payment.split_twice');
            }
            // isset() reads a key set to any value but null (C16 fix round 1: true or false, the same).
            $seen[$split['chargeId']] = true; // @pest-mutate-ignore: TrueToFalse
            if (! $split['amount']->isPositive()) {
                throw new FieldError($field, 'fees.payment.split_nothing');
            }
            if ($split['amount']->compare($owed) > 0) {
                throw new FieldError($field, 'fees.payment.split_over_outstanding');
            }
        }

        $allocated = Money::sum(array_column($manual, 'amount'));
        if ($allocated->compare($amount) > 0) {
            throw new FieldError($field, 'fees.payment.split_over_amount');
        }

        return new AllocationResult($manual, $amount->minus($allocated));
    }
}
