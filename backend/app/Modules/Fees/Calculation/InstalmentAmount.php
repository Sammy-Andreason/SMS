<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Platform\Money\Money;
use App\Platform\Money\RoundingMode;
use Carbon\CarbonImmutable;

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

    /**
     * The discount of an instalment issued at the full price whose discount must be earned (pilot plan F2.1): the
     * full price (of() at no rate) less of() at $discountRate, so the net is exactly what a discount at issue would
     * have charged, rounding included.
     */
    public static function discount(Money $monthly, int $months, string $discountRate, RoundingMode $mode): Money
    {
        return self::of($monthly, $months, '0', $mode)->minus(self::of($monthly, $months, $discountRate, $mode));
    }

    /**
     * What makes two months priced alike, as MonthRange::runs() compares them: the same price and the same plan rate
     * (phase C review I2). ExpectedCharges and over() split by it. The rate comes from PriceBook::discountRate(), which
     * gives every rate as numeric(9,6) does, so one rate is always written one way (re-review R2).
     */
    public static function alike(Money $monthly, string $rate): string
    {
        return $monthly->chhetrum.'|'.$rate;
    }

    /**
     * What one instalment is charged when the price or the rate may change inside it (phase C review I2, ruled:
     * split): $priced, its months that have a price (in order, each with its price and the plan's rate in force),
     * in runs priced alike, as ExpectedCharges splits them, each run priced by of(), the runs summed. The schedule
     * screen's figure for an instalment a new version's month falls inside.
     *
     * @param  list<array{CarbonImmutable, Money, string}>  $priced  [first of month, price, rate]
     */
    public static function over(array $priced, RoundingMode $mode): Money
    {
        $months = [];
        $alike = [];
        $price = [];
        foreach ($priced as [$month, $monthly, $rate]) {
            $months[] = $month;
            $alike[$month->toDateString()] = self::alike($monthly, $rate);
            $price[$month->toDateString()] = [$monthly, $rate];
        }

        $total = Money::zero();
        foreach (MonthRange::runs($months, $alike) as $run) {
            [$monthly, $rate] = $price[$run->first->toDateString()];
            $total = $total->plus(self::of($monthly, $run->months, $rate, $mode));
        }

        return $total;
    }
}
