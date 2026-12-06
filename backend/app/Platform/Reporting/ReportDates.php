<?php

declare(strict_types=1);

namespace App\Platform\Reporting;

use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A report's dates (phase E fix wave, the one rule of every module's reports): every day a report reads from its
 * params, and the school's today, is a calendar day, midnight UTC of the day (as a date column reads), so a range from
 * today ends today and two days compare as days, never as instants in different time zones. A param that is no real
 * `Y-m-d` day is the default.
 */
final class ReportDates
{
    /** $date as a calendar day: midnight UTC of the day it shows in its own time zone. */
    public static function calendarDay(CarbonImmutable $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date->toDateString(), 'UTC');
    }

    /** The school's today as a calendar day. */
    public static function today(): CarbonImmutable
    {
        return self::calendarDay(app(SchoolClock::class)->today());
    }

    /**
     * $params[$key] as a calendar day when it is a real `Y-m-d` day, else $default (as a calendar day).
     *
     * @param  array<string, mixed>  $params
     */
    public static function day(array $params, string $key, CarbonImmutable $default): CarbonImmutable
    {
        $value = $params[$key] ?? null;
        // The plain PHP parse: it answers false for text that is no day, where Carbon's throws.
        $day = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC')) : false;

        return $day !== false && $day->format('Y-m-d') === $value ? CarbonImmutable::instance($day) : self::calendarDay($default);
    }

    /**
     * The range $params name (`from`, `to`): by default this month to today; back to front, the right way round.
     *
     * @param  array<string, mixed>  $params
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    public static function range(array $params): array
    {
        $today = self::today();
        $from = self::day($params, 'from', $today->startOfMonth());
        $to = self::day($params, 'to', $today);

        return $from->greaterThan($to) ? [$to, $from] : [$from, $to];
    }

    /** A day as the kit shows one: 1 Mar 2026. */
    public static function dayText(CarbonImmutable $day): string
    {
        return $day->format(Column::DATE_FORMAT);
    }

    /** "1 Nov 2026 to 30 Nov 2026" in the words of $rangeKey (`:from`, `:to`), or the one day. */
    public static function rangeText(CarbonImmutable $from, CarbonImmutable $to, string $rangeKey): string
    {
        return $from->equalTo($to) ? self::dayText($from) : (string) __($rangeKey, ['from' => self::dayText($from), 'to' => self::dayText($to)]);
    }
}
