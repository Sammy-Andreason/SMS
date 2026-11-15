<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Platform\Money\Money;
use App\Platform\Money\RoundingMode;
use InvalidArgumentException;

/**
 * The amount of one instalment of a plan head (design 3.3, D2): the monthly price × the months it covers × (1 − the
 * plan's discount rate), rounded once, from the exact product, by the school's rounding (`fees.rounding`, half-up to
 * the ngultrum). The net is rounded, not the discount: Nu. 101 at a half off is Nu. 51 (50.50 rounded up), never
 * 101 − 51. Never stored in the schedule; worked out each time.
 */
final class InstalmentAmount
{
    /** The places of a rate as numeric(9,6) stores it, kept exact in its complement. */
    private const int RATE_PLACES = 6;

    /** A rate from 0 to 1, of at most six places. */
    private const string RATE = '/^(?:0(?:\.\d{1,6})?|1(?:\.0{1,6})?)$/D';

    /** @param  string  $discountRate  a decimal from 0 to 1, as numeric(9,6) gives it */
    public static function of(Money $monthly, int $months, string $discountRate, RoundingMode $mode): Money
    {
        if (preg_match(self::RATE, $discountRate) !== 1 || ! is_numeric($discountRate)) {
            throw new InvalidArgumentException('A discount rate is a decimal from 0 to 1, of at most six places.');
        }

        // What is paid of each ngultrum, exactly (1 − rate never has more places than the rate).
        return $monthly->times($months)->percentage(bcsub('1', $discountRate, self::RATE_PLACES), $mode);
    }
}
