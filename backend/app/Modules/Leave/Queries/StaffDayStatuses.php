<?php

declare(strict_types=1);

namespace App\Modules\Leave\Queries;

use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\StaffDaySource;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\People\Models\Staff;
use App\Modules\School\Contracts\SchoolCalendar;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The one place a staff member's day status is decided (plan L3, T32), in this order: a `present` row; else approved
 * leave covering the day (L4), source `leave_approval`; else a `leave` row; else an `absent` row; else `not_marked`
 * on a school day. Approved leave decides only a day that could be marked (a school day, up to today, once joined:
 * ruling T140), so a weekend inside calendar-day leave, or a day still to come, stays as its row (or none) says.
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

        $schoolDays = array_flip(array_map(fn (CarbonImmutable $day): string => $day->toDateString(), $this->calendar->schoolDaysBetween($from, $to)));
        $rows = StaffAttendanceDay::query()->where('staff_id', $staffId)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->get()->keyBy(fn (StaffAttendanceDay $row): string => $row->date->toDateString());
        $leave = $this->approvedLeave($from, $to)->where('staff_id', $staffId)->get(['id', 'from_date', 'to_date']);

        $days = [];
        for ($day = $from; $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
            $key = $day->toDateString();
            $schoolDay = isset($schoolDays[$key]);
            $markable = $schoolDay && $key <= $today && ($joined === null || $joined <= $key);
            $covering = $leave->first(fn (LeaveRequest $request): bool => $request->from_date->toDateString() <= $key && $request->to_date->toDateString() >= $key);
            ['status' => $status, 'source' => $source, 'checked_in_at' => $checkedInAt] = $this->decide($rows->get($key), $covering?->id, $markable);
            $days[] = ['day' => $day, 'school_day' => $schoolDay, 'status' => $status, 'source' => $source, 'checked_in_at' => $checkedInAt];
        }

        return $days;
    }

    /**
     * Every staff member's status on $day: each one not archived who had joined by then (none of a joining date
     * counts as joined), keyed by staff id. `leave_request_id` names the approved leave covering the day when that
     * leave decides it (L4), else null.
     *
     * @return array<string, array{status: 'present'|'leave'|'absent'|'not_marked'|null, source: StaffDaySource|null, checked_in_at: CarbonImmutable|null, leave_request_id: string|null}>
     */
    public function forDay(CarbonImmutable $day): array
    {
        $key = $day->toDateString();
        $markable = $key <= $this->clock->today()->toDateString() && $this->calendar->isSchoolDay($day);
        $rows = StaffAttendanceDay::query()->where('date', $key)->get()->keyBy('staff_id');
        $leave = $this->approvedLeave($day, $day)->get(['id', 'staff_id'])->keyBy('staff_id');

        $staff = Staff::query()->active()
            ->where(fn ($query) => $query->whereNull('joined_on')->orWhere('joined_on', '<=', $key))
            ->orderBy('id')
            ->get(['id']);

        $statuses = [];
        foreach ($staff as $person) {
            $statuses[$person->id] = $this->decide($rows->get($person->id), $leave->get($person->id)?->id, $markable);
        }

        return $statuses;
    }

    /** Whether $day is a school day (the school calendar's rule), for the screens that may not ask School themselves. */
    public function isSchoolDay(CarbonImmutable $day): bool
    {
        return $this->calendar->isSchoolDay($day);
    }

    /**
     * Whether an approved request of $staffId's covers $day, half day or not: the leave that decides the day over any
     * row but present (T32), so an office absent or leave row on it shows nowhere (T216, T217).
     */
    public function onApprovedLeave(string $staffId, CarbonImmutable $day): bool
    {
        return $this->approvedLeave($day, $day)->where('staff_id', $staffId)->exists();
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
     * T32's order for one person and day, from their row (if any), the approved leave covering the day (if any) and
     * whether the day could be marked.
     *
     * @return array{status: 'present'|'leave'|'absent'|'not_marked'|null, source: StaffDaySource|null, checked_in_at: CarbonImmutable|null, leave_request_id: string|null}
     */
    private function decide(?StaffAttendanceDay $row, ?string $leaveRequestId, bool $markable): array
    {
        if ($row?->status !== StaffDayStatus::Present && $leaveRequestId !== null && $markable) {
            return ['status' => 'leave', 'source' => StaffDaySource::LeaveApproval, 'checked_in_at' => null, 'leave_request_id' => $leaveRequestId];
        }

        $status = match (true) {
            $row?->status === StaffDayStatus::Present => 'present',
            $row?->status === StaffDayStatus::Leave => 'leave',
            $row?->status === StaffDayStatus::Absent => 'absent',
            $markable => 'not_marked',
            default => null,
        };

        return ['status' => $status, 'source' => $row?->source, 'checked_in_at' => $row?->checked_in_at, 'leave_request_id' => null];
    }

    /**
     * The approved requests with a day from $from to $to.
     *
     * @return Builder<LeaveRequest>
     */
    private function approvedLeave(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return LeaveRequest::query()
            ->where('status', LeaveRequestStatus::Approved)
            ->where('from_date', '<=', $to->toDateString())
            ->where('to_date', '>=', $from->toDateString())
            ->orderBy('from_date');
    }
}
