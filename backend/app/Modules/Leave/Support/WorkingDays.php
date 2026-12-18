<?php

declare(strict_types=1);

namespace App\Modules\Leave\Support;

use App\Modules\People\Models\Staff;
use App\Modules\School\Contracts\SchoolCalendar;
use App\Modules\School\Contracts\StaffCalendar;
use Carbon\CarbonImmutable;

/**
 * One staff member's working days (design 2026-12-18), the one place Leave decides them. For someone who works during
 * student breaks (the staff record's switch) a working day is a staff working day: a school weekday outside every
 * "everyone is off" closure, whatever the academic year (School's StaffCalendar). For anyone else it is a school day
 * (School's SchoolCalendar), as every staff day was before the switch. The switch is read from the Staff given, as it
 * is now: a writer passes the row it holds FOR UPDATE, so a change made a moment before counts. Each calendar reads
 * its school once per instance, so a board of many people costs no more than one.
 */
final readonly class WorkingDays
{
    public function __construct(private SchoolCalendar $school, private StaffCalendar $staff) {}

    public function isWorkingDay(Staff $staff, CarbonImmutable $day): bool
    {
        return $staff->works_during_breaks ? $this->staff->isStaffWorkingDay($day) : $this->school->isSchoolDay($day);
    }

    /**
     * $staff's working days from $from to $to, both included, in order.
     *
     * @return list<CarbonImmutable>
     */
    public function between(Staff $staff, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $staff->works_during_breaks ? $this->staff->staffWorkingDaysBetween($from, $to) : $this->school->schoolDaysBetween($from, $to);
    }

    /** How many working days $staff has from $from to $to, both included; 0 when $to is before $from. */
    public function count(Staff $staff, CarbonImmutable $from, CarbonImmutable $to): int
    {
        return count($this->between($staff, $from, $to));
    }

    /** Whether $day is a school day (the student calendar's rule), for the screens that may not ask School themselves. */
    public function isSchoolDay(CarbonImmutable $day): bool
    {
        return $this->school->isSchoolDay($day);
    }
}
