<?php

declare(strict_types=1);

namespace App\Modules\Leave\Contracts;

use Carbon\CarbonImmutable;

/**
 * Who is in, on leave, absent and not marked yet on a day, for part 3's principal app (plan D1; part 3's "Needs from
 * Part 2" item 1) and the school home: the current school's staff who are not archived and had joined by the day.
 * Bound in LeaveServiceProvider.
 */
interface StaffToday
{
    /** The board on $date: on a day that is not a school day (or is still to come) nobody is "not marked". */
    public function on(CarbonImmutable $date): StaffTodayView;
}
