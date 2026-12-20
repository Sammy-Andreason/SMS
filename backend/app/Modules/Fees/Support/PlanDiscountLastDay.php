<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\Calculation\OfferLastDay;
use App\Platform\Settings\Settings;
use Carbon\CarbonImmutable;

/**
 * The school's fixed last day to earn a discount by paying in time (the pilot accountant's answers of 21 December
 * 2026: the year paid by 31 March earns 5%, and paying in full later earns none), the setting
 * `fees.plan_discount.last_day`: a day and a month as `MM-DD`, or blank (the default) for none, where each offer runs
 * its plan's days from the day the charge is made (R29). It applies to plans whose discount must be earned (a plan
 * term with days to pay within), to charges made from the day it is saved: a charge already made keeps the last day
 * written on it. Saved on the Calendar screen (fees.setup.manage).
 */
final class PlanDiscountLastDay
{
    public const string SETTING = 'fees.plan_discount.last_day';

    /** @return list<string> every day of a year as `MM-DD` (29 February left out: it is not in every year) */
    public static function values(): array
    {
        $values = [];
        $first = CarbonImmutable::parse('2026-01-01', 'UTC');
        for ($n = 0; $n < 365; $n++) {
            $values[] = $first->addDays($n)->format('m-d');
        }

        return $values;
    }

    /** The school's setting as stored: `MM-DD`, or null for none. */
    public static function stored(): ?string
    {
        $value = app(Settings::class)->string(self::SETTING);

        return $value === '' ? null : $value;
    }

    /** The last day in the academic year that starts on $yearStartsOn, or null where the school has none. */
    public static function inYear(CarbonImmutable $yearStartsOn, ?string $stored): ?CarbonImmutable
    {
        return $stored === null ? null : OfferLastDay::inYear($stored, $yearStartsOn);
    }

    /** `MM-DD` as people read it: "31 March". */
    public static function label(string $stored): string
    {
        return CarbonImmutable::parse('2026-'.$stored, 'UTC')->translatedFormat('j F');
    }
}
