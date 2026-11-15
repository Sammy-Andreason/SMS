<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Platform\Money\Money;
use App\Platform\Money\RoundingMode;

/**
 * The amount of one instalment of a plan head (design 3.3, D2; ruling M2): the monthly price × the months it covers ×
 * (1 − the plan's discount rate), rounded once, from the exact product, by the school's rounding (`fees.rounding`,
 * half-up to the ngultrum). The net is rounded, not the discount: Nu. 101 at a half off is Nu. 51 (50.50 rounded up),
 * never 101 − 51. C5a prices a part instalment (fewer months) through this same function. Never stored in the
 * schedule; worked out each time.
 */
final class InstalmentAmount
{
    /** @param  string  $discountRate  a decimal from 0 to 1, as numeric(9,6) gives it (Money::percentageOff refuses others) */
    public static function of(Money $monthly, int $months, string $discountRate, RoundingMode $mode): Money
    {
        return $monthly->times($months)->percentageOff($discountRate, $mode);
    }
}
