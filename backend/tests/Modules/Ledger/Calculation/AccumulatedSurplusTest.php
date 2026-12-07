<?php

declare(strict_types=1);

use App\Modules\Ledger\Calculation\AccumulatedSurplus;
use App\Platform\Money\Money;

/*
 * No closing entries (D47): the balance sheet works out the accumulated surplus as 3100's posted (opening) balance plus
 * every earlier financial year's income less expenditure, and the year's own surplus apart.
 */

it('income 900,000 and expenditure 650,000 before the year, with 100,000 posted on 3100, gives accumulated surplus 350,000', function (): void {
    expect(AccumulatedSurplus::asOf(Money::ngultrum(100_000), Money::ngultrum(900_000), Money::ngultrum(650_000))->equals(Money::ngultrum(350_000)))->toBeTrue();
});

it('carries a deficit as a negative surplus', function (): void {
    expect(AccumulatedSurplus::asOf(Money::ngultrum(10_000), Money::ngultrum(50_000), Money::ngultrum(80_000))->chhetrum)->toBe(-2_000_000)
        ->and(AccumulatedSurplus::forYear(Money::ngultrum(1_200), Money::ngultrum(1_000))->chhetrum)->toBe(20_000)
        ->and(AccumulatedSurplus::forYear(Money::ngultrum(1_000), Money::ngultrum(1_200))->chhetrum)->toBe(-20_000);
});
