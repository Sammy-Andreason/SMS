<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Platform\Http\FieldError;
use App\Platform\Money\Money;

/**
 * Which charges a student's money settles (design 3.8, D15, D16), pure. By default the open charges in order, oldest
 * due day first across all the student's years, then by the fee head's position (Tuition first), then by charge id,
 * each settled as far as the money goes. A split the clerk typed ($manual) is only checked: every charge named is one
 * of $open, named once, with an amount above nothing and no more than its outstanding, and together no more than the
 * money. What is left either way is advance.
 *
 * Refused on $field (`allocation` unless the caller names its own, as a payment's line): a charge that is not open for the student (`fees.payment.split_not_open`), named
 * twice (`fees.payment.split_twice`) or given nothing (`fees.payment.split_nothing`); more than a charge's outstanding
 * (`fees.payment.split_over_outstanding`); more than the money (`fees.payment.split_over_amount`).
 */
final class Allocator
{
    /**
     * @param  list<OpenCharge>  $open
     * @param  list<array{chargeId: string, amount: Money}>|null  $manual
     */
    public static function allocate(Money $amount, array $open, ?array $manual = null, string $field = 'allocation'): AllocationResult
    {
        return $manual === null ? self::byDefault($amount, $open) : self::checked($amount, $open, $manual, $field);
    }

    /** @param  list<OpenCharge>  $open */
    private static function byDefault(Money $amount, array $open): AllocationResult
    {
        usort($open, fn (OpenCharge $a, OpenCharge $b): int => [$a->dueOn->toDateString(), $a->headPosition, $a->chargeId] <=> [$b->dueOn->toDateString(), $b->headPosition, $b->chargeId]);

        $allocations = [];
        $left = $amount;
        foreach ($open as $charge) {
            $settled = $left->min($charge->outstanding);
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
    private static function checked(Money $amount, array $open, array $manual, string $field): AllocationResult
    {
        $outstanding = [];
        foreach ($open as $charge) {
            $outstanding[$charge->chargeId] = $charge->outstanding;
        }

        $seen = [];
        foreach ($manual as $split) {
            $owed = $outstanding[$split['chargeId']] ?? throw new FieldError($field, 'fees.payment.split_not_open');
            if (isset($seen[$split['chargeId']])) {
                throw new FieldError($field, 'fees.payment.split_twice');
            }
            $seen[$split['chargeId']] = true;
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
