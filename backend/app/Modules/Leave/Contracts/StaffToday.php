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
    /**
     * The board on $date. Each person is decided by their own working days (design 2026-12-18): nobody is "not
     * marked" on a day that is not theirs to work (a weekend, an "everyone is off" closure, a day still to come, and
     * for someone who does not work during student breaks any day that is not a school day). On a students-away
     * weekday the lists therefore hold only the staff who work during breaks, and anyone with a row from before.
     */
    public function on(CarbonImmutable $date): StaffTodayView;
}
