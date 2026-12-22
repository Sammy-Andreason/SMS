<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use Carbon\CarbonImmutable;

/**
 * A school's fixed last day to earn a discount by paying in time (`fees.plan_discount.last_day`; the pilot: 31 March),
 * pure. The school keeps a day and a month, `MM-DD`, for every year; in one academic year it is the first such day on
 * or after the year's first day, so a year from 1 March 2026 with `03-31` has 31 March 2026, and never the next
 * year's. ExpectedCharges reads it (EnrolmentFacts::$offerLastDay): a charge made after it carries no offer.
 */
final class OfferLastDay
{
    public static function inYear(string $monthDay, CarbonImmutable $yearStartsOn): CarbonImmutable
    {
        $start = CalendarDay::of($yearStartsOn);
        [$month, $day] = explode('-', $monthDay);
        $inYear = $start->setDate($start->year, (int) $month, (int) $day);

        return $inYear->lessThan($start) ? $inYear->addYear() : $inYear;
    }
}
