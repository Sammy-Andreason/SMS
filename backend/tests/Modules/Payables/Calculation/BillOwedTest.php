<?php

declare(strict_types=1);

use App\Modules\Payables\Calculation\BillOwed;
use App\Platform\Money\InvalidAmount;
use App\Platform\Money\Money;

// What a bill still owes: its total less what payments that stand have put on it (E3 adds the payments).

it('owes its total less what is allocated, and nothing once paid in full', function (): void {
    expect(BillOwed::of(Money::ngultrum(12_500), Money::zero())->format())->toBe('Nu. 12,500.00')
        ->and(BillOwed::of(Money::ngultrum(12_500), Money::ngultrum(4_500))->format())->toBe('Nu. 8,000.00')
        ->and(BillOwed::of(Money::ngultrum(12_500), Money::ngultrum(12_500))->isZero())->toBeTrue();
});

it('refuses an allocation above the total: a bill is never paid beyond what it owes', function (): void {
    expect(fn () => BillOwed::of(Money::ngultrum(100), Money::chhetrum(10_001)))->toThrow(InvalidAmount::class);
});
