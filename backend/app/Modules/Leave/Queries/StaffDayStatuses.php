<?php

declare(strict_types=1);

namespace App\Modules\Leave\Queries;

use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\StaffDaySource;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\Leave\Support\WorkingDays;
use App\Modules\People\Models\Staff;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The one place a staff member's day status is decided (plan L3, T32), in this order: a `present` row; else approved
 * leave covering the day (L4), source `leave_approval`; else a `leave` row; else an `absent` row; else `not_marked`
 * on a working day of theirs. Approved leave decides only a day that could be marked (a working day of the person's,
 * up to today, once joined: ruling T140), so a weekend inside calendar-day leave, or a day still to come, stays as its
 * row (or none) says. A day with no row that is not a working day of theirs, is still to come, or is before the
 * person joined has no status (null): nobody is "not marked" on a weekend, a holiday, tomorrow, or before they worked
 * here. Whose working day a day is comes from WorkingDays (design 2026-12-18): a school day for everyone, and a
 * students-away weekday too for someone who works during student breaks on that day (the switch's history, so a
 * change never rewrites the days before it: review I1). In a Day, `working_day` is that, the person's own working day,
 * and `school_day` stays the students' school day, as the app's month has always had it (review M4).
 *
 * @phpstan-type Day array{day: CarbonImmutable, school_day: bool, working_day: bool, status: 'present'|'leave'|'absent'|'not_marked'|null, source: StaffDaySource|null, checked_in_at: CarbonImmutable|null}
 * @phpstan-type Counts array{present: int, leave: int, absent: int, not_marked: int}
 */
final readonly class StaffDayStatuses
{
    public function __construct(private WorkingDays $working, private SchoolClock $clock) {}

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

        $workingDays = array_flip(array_map(fn (CarbonImmutable $day): string => $day->toDateString(), $this->working->between($staffId, $from, $to)));
        $rows = StaffAttendanceDay::query()->where('staff_id', $staffId)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->get()->keyBy(fn (StaffAttendanceDay $row): string => $row->date->toDateString());
        $leave = $this->approvedLeave($from, $to)->where('staff_id', $staffId)->get(['id', 'from_date', 'to_date']);

        $days = [];
        for ($day = $from; $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
            $key = $day->toDateString();
            $workingDay = isset($workingDays[$key]);
            $markable = $workingDay && $key <= $today && ($joined === null || $joined <= $key);
            $covering = $leave->first(fn (LeaveRequest $request): bool => $request->from_date->toDateString() <= $key && $request->to_date->toDateString() >= $key);
            ['status' => $status, 'source' => $source, 'checked_in_at' => $checkedInAt] = $this->decide($rows->get($key), $covering?->id, $markable);
            $days[] = ['day' => $day, 'school_day' => $this->working->isSchoolDay($day), 'working_day' => $workingDay, 'status' => $status, 'source' => $source, 'checked_in_at' => $checkedInAt];
        }

        return $days;
    }

    /**
     * Every staff member's status on $day: each one not archived who had joined by then (none of a joining date
     * counts as joined), keyed by staff id. Each is decided by their own working days, so on a students-away day only
     * those who work during student breaks can be "not marked". `leave_request_id` names the approved leave covering the day when that
     * leave decides it (L4), else null.
     *
     * @return array<string, array{status: 'present'|'leave'|'absent'|'not_marked'|null, source: StaffDaySource|null, checked_in_at: CarbonImmutable|null, leave_request_id: string|null}>
     */
    public function forDay(CarbonImmutable $day): array
    {
        $key = $day->toDateString();
        $upToToday = $key <= $this->clock->today()->toDateString();
        $rows = StaffAttendanceDay::query()->where('date', $key)->get()->keyBy('staff_id');
        $leave = $this->approvedLeave($day, $day)->get(['id', 'staff_id'])->keyBy('staff_id');

        $staffIds = $this->staffOn($key);
        $working = array_flip($this->working->whoWorksOn($staffIds, $day));

        $statuses = [];
        foreach ($staffIds as $id) {
            $statuses[$id] = $this->decide($rows->get($id), $leave->get($id)?->id, $upToToday && isset($working[$id]));
        }

        return $statuses;
    }

    /** Whether $day is a school day (the school calendar's rule), for the screens that may not ask School themselves. */
    public function isSchoolDay(CarbonImmutable $day): bool
    {
        return $this->working->isSchoolDay($day);
    }

    /**
     * The staff for whom $day is a working day, of those forDay() lists (not archived, joined by then): everyone on a
     * school day, those who work during student breaks that day on a students-away weekday, nobody on a weekend or inside an
     * "everyone is off" closure. The board's line on a students-away day, and whether there is anyone to mark.
     *
     * @return list<string> staff ids
     */
    public function workingOn(CarbonImmutable $day): array
    {
        return $this->working->whoWorksOn($this->staffOn($day->toDateString()), $day);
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
     * How many of the person's working days in $days were present, on leave, absent and not marked (the app's month,
     * prototype `MyAttendanceTab`): a day with no status, or one that is not a working day of theirs, is not counted.
     *
     * @param  list<Day>  $days
     * @return Counts
     */
    public function counts(array $days): array
    {
        $counts = ['present' => 0, 'leave' => 0, 'absent' => 0, 'not_marked' => 0];
        foreach ($days as $day) {
            if ($day['working_day'] && $day['status'] !== null) {
                $counts[$day['status']]++;
            }
        }

        return $counts;
    }

    /**
     * The staff a day's board is about: not archived, joined by $key (none of a joining date counts as joined).
     *
     * @return list<string> staff ids
     */
    private function staffOn(string $key): array
    {
        /** @var list<string> $ids */
        $ids = Staff::query()->active()
            ->where(fn ($query) => $query->whereNull('joined_on')->orWhere('joined_on', '<=', $key))
            ->orderBy('id')
            ->pluck('id')->all();

        return $ids;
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
