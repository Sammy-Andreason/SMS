<?php

declare(strict_types=1);

namespace App\Modules\Leave\Support;

use App\Modules\People\Models\StaffBreakSwitch;
use App\Modules\School\Contracts\SchoolCalendar;
use App\Modules\School\Contracts\StaffCalendar;
use Carbon\CarbonImmutable;

/**
 * One staff member's working days (design 2026-12-18), the one place Leave decides them. On a day they work during
 * student breaks, a working day is a staff working day: a school weekday outside every "everyone is off" closure,
 * whatever the academic year (School's StaffCalendar). On any other day it is a school day (School's SchoolCalendar),
 * as every staff day was before the switch.
 *
 * Whether they work during breaks on a day comes from the switch's history (People's StaffBreakSwitch, review I1),
 * never from the staff record's current value: the row with the latest effective_from on or before the day, the
 * latest written when two share a day; no row yet means no. So a change applies from the day it is made, and the days
 * before it stay as they were. The history is read on every question: a writer that asks after taking the staff row
 * FOR UPDATE (as SaveStaff holds it while it writes a row) sees a change made a moment before.
 *
 * Every school day is also a staff working day (no closure at all is stricter than no closure for everyone), which
 * between() and whoWorksOn() rely on. Each calendar reads its school once per instance.
 */
final readonly class WorkingDays
{
    public function __construct(private SchoolCalendar $school, private StaffCalendar $staff) {}

    public function isWorkingDay(string $staffId, CarbonImmutable $day): bool
    {
        $key = $day->toDateString();

        return self::inForce($this->history([$staffId], $key)[$staffId] ?? [], $key) ? $this->staff->isStaffWorkingDay($day) : $this->school->isSchoolDay($day);
    }

    /**
     * $staffId's working days from $from to $to, both included, in order: each staff working day that is a school
     * day, or on which they work during breaks.
     *
     * @return list<CarbonImmutable>
     */
    public function between(string $staffId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = $this->history([$staffId], $to->toDateString())[$staffId] ?? [];

        $days = [];
        foreach ($this->staff->staffWorkingDaysBetween($from, $to) as $day) {
            if (self::inForce($rows, $day->toDateString()) || $this->school->isSchoolDay($day)) {
                $days[] = $day;
            }
        }

        return $days;
    }

    /** How many working days $staffId has from $from to $to, both included; 0 when $to is before $from. */
    public function count(string $staffId, CarbonImmutable $from, CarbonImmutable $to): int
    {
        return count($this->between($staffId, $from, $to));
    }

    /**
     * Those of $staffIds for whom $day is a working day, in the order given: all of them on a school day, none on a
     * day that is not a staff working day, and on a students-away weekday those who work during breaks that day (one
     * read of the history for them all).
     *
     * @param  list<string>  $staffIds
     * @return list<string>
     */
    public function whoWorksOn(array $staffIds, CarbonImmutable $day): array
    {
        if ($this->school->isSchoolDay($day)) {
            return $staffIds;
        }
        if (! $this->staff->isStaffWorkingDay($day)) {
            return [];
        }

        $key = $day->toDateString();
        $history = $this->history($staffIds, $key);

        return array_values(array_filter($staffIds, fn (string $id): bool => self::inForce($history[$id] ?? [], $key)));
    }

    /** Whether $day is a school day (the student calendar's rule), for the screens that may not ask School themselves. */
    public function isSchoolDay(CarbonImmutable $day): bool
    {
        return $this->school->isSchoolDay($day);
    }

    /**
     * Each of $staffIds' settings of the switch in force from a day on or before $upTo, oldest first (two of the same
     * day in the order they were written).
     *
     * @param  list<string>  $staffIds
     * @return array<string, list<array{string, bool}>> staff id => [effective from (Y-m-d), works during breaks]
     */
    private function history(array $staffIds, string $upTo): array
    {
        $rows = StaffBreakSwitch::query()->whereIn('staff_id', $staffIds)->where('effective_from', '<=', $upTo)
            ->orderBy('effective_from')->orderBy('id')->get(['staff_id', 'works_during_breaks', 'effective_from']);

        $history = [];
        foreach ($rows as $row) {
            $history[$row->staff_id][] = [$row->effective_from->toDateString(), $row->works_during_breaks];
        }

        return $history;
    }

    /**
     * The switch in force on $day by $rows (oldest first): the last one in force from a day on or before it; no (the
     * school days) when there is none.
     *
     * @param  list<array{string, bool}>  $rows
     */
    private static function inForce(array $rows, string $day): bool
    {
        $value = false;
        foreach ($rows as [$from, $works]) {
            if ($from <= $day) {
                $value = $works;
            }
        }

        return $value;
    }
}
