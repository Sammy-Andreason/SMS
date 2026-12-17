<?php

declare(strict_types=1);

namespace App\Modules\Leave\Support;

use Carbon\CarbonImmutable;

/**
 * The leave year (T17): twelve months from the first of `leave.year_start_month`, named by the calendar year it
 * starts in. Pure: the caller reads the start month from the setting. A time of day is ignored.
 */
final class LeaveYear
{
    /** How many days into a new leave year the office may still record days against the year before (D27). */
    public const int LATE_RECORD_DAYS = 30;

    /** The leave year $date falls in: the calendar year in which that leave year starts. */
    public static function containing(CarbonImmutable $date, int $startMonth): int
    {
        return $date->month >= $startMonth ? $date->year : $date->year - 1;
    }

    /** The first day of leave year $year. */
    public static function start(int $year, int $startMonth): CarbonImmutable
    {
        // Midnight: createStrict's hour, minute and second are 0 unless given.
        return CarbonImmutable::createStrict($year, $startMonth, 1);
    }

    /** The last day of leave year $year. */
    public static function end(int $year, int $startMonth): CarbonImmutable
    {
        return self::start($year, $startMonth)->addYear()->subDay();
    }

    /** The last day days may still be recorded against leave year $year: the 30th day of the year after (D27). */
    public static function lateRecordUntil(int $year, int $startMonth): CarbonImmutable
    {
        return self::start($year + 1, $startMonth)->addDays(self::LATE_RECORD_DAYS - 1);
    }

    /**
     * The months of leave year $year a joiner is there for: 12 with no joining date or one on or before the year's
     * first day; 0 when they join after its last day; else the joining month, whatever its day, to the year's last
     * month, both included.
     */
    public static function monthsLeft(?CarbonImmutable $joinedOn, int $year, int $startMonth): int
    {
        $start = self::start($year, $startMonth);

        if ($joinedOn === null || $joinedOn->startOfDay()->lessThanOrEqualTo($start)) {
            return 12;
        }

        if ($joinedOn->startOfDay()->greaterThan(self::end($year, $startMonth))) {
            return 0;
        }

        return 12 - (($joinedOn->year - $start->year) * 12 + $joinedOn->month - $start->month);
    }

    /**
     * A year select's options: each year as its own value and label (PHP keeps the year keys as integers).
     *
     * @param  list<int>  $years
     * @return array<int, string>
     */
    public static function options(array $years): array
    {
        $labels = array_map('strval', $years);

        return array_combine($years, $labels);
    }
}
