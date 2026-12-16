<?php

declare(strict_types=1);

namespace App\Modules\Leave\Queries;

use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\StaffDaySource;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\People\Models\Staff;
use App\Modules\School\Contracts\SchoolCalendar;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;

/**
 * The one place a staff member's day status is decided (plan L3, T32), in this order: a `present` row; else approved
 * leave covering the day (L4 adds it); else a `leave` row; else an `absent` row; else `not_marked` on a school day.
 * A day with no row that is not a school day, is still to come, or is before the person joined has no status (null):
 * nobody is "not marked" on a weekend, a holiday, tomorrow, or before they worked here.
 *
 * @phpstan-type Day array{day: CarbonImmutable, school_day: bool, status: 'present'|'leave'|'absent'|'not_marked'|null, source: StaffDaySource|null, checked_in_at: CarbonImmutable|null}
 * @phpstan-type Counts array{present: int, leave: int, absent: int, not_marked: int}
 */
final readonly class StaffDayStatuses
{
    public function __construct(private SchoolCalendar $calendar, private SchoolClock $clock) {}

    /**
     * One person's days from $from to $to, both included, in order.
     *
     * @return list<Day>
     */
    public function forStaff(string $staffId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $from = $from->startOfDay();
        $to = $to->startOfDay();
        $today = $this->clock->today()->toDateString();
        $joined = Staff::query()->findOrFail($staffId)->joined_on?->toDateString();

        $schoolDays = array_fill_keys(array_map(fn (CarbonImmutable $day): string => $day->toDateString(), $this->calendar->schoolDaysBetween($from, $to)), true);
        $rows = StaffAttendanceDay::query()->where('staff_id', $staffId)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->get()->keyBy(fn (StaffAttendanceDay $row): string => $row->date->toDateString());

        $days = [];
        for ($day = $from; $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
            $key = $day->toDateString();
            $schoolDay = isset($schoolDays[$key]);
            $markable = $schoolDay && $key <= $today && ($joined === null || $joined <= $key);
            $days[] = ['day' => $day, 'school_day' => $schoolDay, ...$this->decide($rows->get($key), $markable)];
        }

        return $days;
    }

    /**
     * Every staff member's status on $day: each one not archived who had joined by then (none of a joining date
     * counts as joined), keyed by staff id. `leave_request_id` names the approved leave covering the day (L4).
     *
     * @return array<string, array{status: 'present'|'leave'|'absent'|'not_marked'|null, source: StaffDaySource|null, checked_in_at: CarbonImmutable|null, leave_request_id: string|null}>
     */
    public function forDay(CarbonImmutable $day): array
    {
        $key = $day->toDateString();
        $markable = $key <= $this->clock->today()->toDateString() && $this->calendar->isSchoolDay($day);
        $rows = StaffAttendanceDay::query()->where('date', $key)->get()->keyBy('staff_id');

        $staff = Staff::query()->active()
            ->where(fn ($query) => $query->whereNull('joined_on')->orWhere('joined_on', '<=', $key))
            ->orderBy('id')
            ->get(['id']);

        $statuses = [];
        foreach ($staff as $person) {
            $statuses[$person->id] = [...$this->decide($rows->get($person->id), $markable), 'leave_request_id' => null];
        }

        return $statuses;
    }

    /**
     * How many of the school days in $days were present, on leave, absent and not marked (the app's month, prototype
     * `MyAttendanceTab`): a day with no status, or one that is not a school day, is not counted.
     *
     * @param  list<Day>  $days
     * @return Counts
     */
    public function counts(array $days): array
    {
        $counts = ['present' => 0, 'leave' => 0, 'absent' => 0, 'not_marked' => 0];
        foreach ($days as $day) {
            if ($day['school_day'] && $day['status'] !== null) {
                $counts[$day['status']]++;
            }
        }

        return $counts;
    }

    /**
     * T32's order for one person and day, from their row (if any) and whether an unmarked day counts as not marked.
     *
     * @return array{status: 'present'|'leave'|'absent'|'not_marked'|null, source: StaffDaySource|null, checked_in_at: CarbonImmutable|null}
     */
    private function decide(?StaffAttendanceDay $row, bool $markable): array
    {
        $status = match (true) {
            $row?->status === StaffDayStatus::Present => 'present',
            // L4: approved leave covering the day ranks here, below present and above the office's marks.
            $row?->status === StaffDayStatus::Leave => 'leave',
            $row?->status === StaffDayStatus::Absent => 'absent',
            $markable => 'not_marked',
            default => null,
        };

        return ['status' => $status, 'source' => $row?->source, 'checked_in_at' => $row?->checked_in_at];
    }
}
