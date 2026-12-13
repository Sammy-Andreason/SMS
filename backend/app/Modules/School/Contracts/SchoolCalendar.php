<?php

declare(strict_types=1);

namespace App\Modules\School\Contracts;

use Carbon\CarbonImmutable;

/**
 * The current school's school days, for any module that declares `school`. A school day is one of the school's
 * weekdays (the `school.weekdays` setting), not inside a closure (a holiday or a break), and inside one of its
 * academic years. Dates in, dates and ints out; a time of day is ignored. Bound to School\Calendar\SchoolDayCalendar,
 * a fresh instance per resolve: resolve it per request or job, never keep it across schools.
 */
interface SchoolCalendar
{
    public function isSchoolDay(CarbonImmutable $date): bool;

    /** The school days from $from to $to, both included; 0 when $to is before $from. */
    public function countSchoolDays(CarbonImmutable $from, CarbonImmutable $to): int;

    /**
     * The school days from $from to $to, both included, in order.
     *
     * @return list<CarbonImmutable>
     */
    public function schoolDaysBetween(CarbonImmutable $from, CarbonImmutable $to): array;

    /** The last school day strictly before $date, or null when none of the 366 days before it is one. */
    public function previousSchoolDay(CarbonImmutable $date): ?CarbonImmutable;

    /** The school days after $date up to $today, $today included (0 when $today is not after $date). */
    public function schoolDaysAgo(CarbonImmutable $date, CarbonImmutable $today): int;
}
