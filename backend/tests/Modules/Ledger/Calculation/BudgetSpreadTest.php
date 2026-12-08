<?php

declare(strict_types=1);

use App\Modules\Ledger\Calculation\BudgetSpread;
use App\Platform\Money\Money;

/*
 * A yearly budget line spread over the months (design 3.13; D49): evenly, the remainder in the last month.
 */

/**
 * @param  list<Money>  $months
 * @return list<int>
 */
function spreadChhetrum(array $months): array
{
    return array_map(fn (Money $month): int => $month->chhetrum, $months);
}

it('Nu. 100,000 over twelve months is eleven of 8,333.33 and a last of 8,333.37', function (): void {
    $months = BudgetSpread::monthly(Money::ngultrum(100_000), 12);

    expect(spreadChhetrum($months))->toBe([...array_fill(0, 11, 833_333), 833_337])
        ->and(Money::sum($months)->equals(Money::ngultrum(100_000)))->toBeTrue();
});

it('spreads an even amount evenly, a small one into the last month, and over another number of months', function (): void {
    expect(spreadChhetrum(BudgetSpread::monthly(Money::ngultrum(120_000), 12)))->toBe(array_fill(0, 12, 1_000_000))
        ->and(spreadChhetrum(BudgetSpread::monthly(Money::chhetrum(11), 12)))->toBe([...array_fill(0, 11, 0), 11])
        ->and(spreadChhetrum(BudgetSpread::monthly(Money::chhetrum(10), 3)))->toBe([3, 3, 4])
        ->and(spreadChhetrum(BudgetSpread::monthly(Money::chhetrum(7), 1)))->toBe([7])
        // A deduction (below nothing) spreads the same way, below nothing.
        ->and(spreadChhetrum(BudgetSpread::monthly(Money::chhetrum(-10), 3)))->toBe([-3, -3, -4]);

    expect(spreadChhetrum(BudgetSpread::monthly(Money::zero(), 3)))->toBe([0, 0, 0])
        ->and(fn () => BudgetSpread::monthly(Money::chhetrum(10), 0))->toThrow(InvalidArgumentException::class, 'A year is spread over one month or more.');
});
