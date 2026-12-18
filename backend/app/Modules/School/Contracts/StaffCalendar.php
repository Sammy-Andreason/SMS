<?php

declare(strict_types=1);

namespace App\Modules\School\Contracts;

use Carbon\CarbonImmutable;

/**
 * The current school's staff working days, for any module that declares `school` (design 2026-12-18). A staff working
 * day is one of the school's weekdays (the `school.weekdays` setting) that is inside no "everyone is off" closure. The
 * academic year does not limit it, and a "students only" closure does not close it: the gap between two academic
 * years and a student break are working time for staff. Whether one person works such a day is their own record's
 * to say (People's "works during student breaks"); this answers for the school. Dates in, dates out; a time of day is
 * ignored. Bound to School\Calendar\StaffWorkingCalendar, a fresh instance per resolve: resolve it per request or
 * job, never keep it across schools.
 */
interface StaffCalendar
{
    public function isStaffWorkingDay(CarbonImmutable $date): bool;

    /**
     * The staff working days from $from to $to, both included, in order; none when $to is before $from.
     *
     * @return list<CarbonImmutable>
     */
    public function staffWorkingDaysBetween(CarbonImmutable $from, CarbonImmutable $to): array;
}
