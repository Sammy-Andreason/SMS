<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

/**
 * A plan discount (design 3.3, D2) as fee_schedule_plan_terms.discount_rate holds it: a decimal from 0 up to (not
 * including) 1, of at most six places (`0.05` is five percent), and as the schedule screen shows it, in percent.
 * Money::percentageOff takes the rate off an amount.
 */
final class DiscountRate
{
    /** What a stored rate may be: 0 up to (not including) 1, at most six places. */
    private const string RATE = '/^0(?:\.\d{1,6})?$/D';

    /** A discount as typed, in percent: up to 99.9999. */
    private const string PERCENT = '/^\d{1,2}(?:\.\d{1,4})?$/D';

    /** The places numeric(9,6) keeps. */
    private const int PLACES = 6;

    /** @phpstan-assert-if-true numeric-string $rate */
    public static function isValid(string $rate): bool
    {
        return preg_match(self::RATE, $rate) === 1 && is_numeric($rate);
    }

    /** A percent as typed, as a rate of six places (`5` is `0.050000`); blank is none; null when it is no percent below 100. */
    public static function fromPercent(string $typed): ?string
    {
        $typed = trim($typed);

        if ($typed === '') {
            return '0';
        }

        return preg_match(self::PERCENT, $typed) === 1 && is_numeric($typed) ? bcdiv($typed, '100', self::PLACES) : null;
    }

    /** A rate as its percent, without trailing zeros: `0.050000` is `5`, `0.125000` is `12.5`. */
    public static function toPercent(string $rate): string
    {
        $percent = is_numeric($rate) ? bcmul($rate, '100', self::PLACES - 2) : '0';

        return str_contains($percent, '.') ? rtrim(rtrim($percent, '0'), '.') : $percent;
    }

    /** A valid rate as numeric(9,6) gives it back (`0.05` is `0.050000`), to compare with a stored one. */
    public static function normalise(string $rate): string
    {
        return is_numeric($rate) ? bcadd($rate, '0', self::PLACES) : $rate;
    }
}
