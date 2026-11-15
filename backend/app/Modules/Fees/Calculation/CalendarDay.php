<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use Carbon\CarbonImmutable;

/**
 * A date as a calendar day: midnight UTC of the day $date shows in its own time zone. SchoolClock::today() gives
 * midnight in the school's zone (for Thimphu, 18:00 UTC the day before) and a date column gives midnight UTC, so
 * comparing them as instants would put the school's 1 March before an instalment issued on 1 March. Every date the
 * calculation reads is made one of these first, so it compares days, never instants, and returns plain days.
 */
final class CalendarDay
{
    public static function of(CarbonImmutable $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date->toDateString(), 'UTC');
    }

    public static function orNull(?CarbonImmutable $date): ?CarbonImmutable
    {
        return $date === null ? null : self::of($date);
    }
}
