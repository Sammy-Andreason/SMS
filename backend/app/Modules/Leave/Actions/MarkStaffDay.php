<?php

declare(strict_types=1);

namespace App\Modules\Leave\Actions;

use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\Queries\StaffDayStatuses;
use App\Modules\Leave\StaffDaySource;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\Leave\Support\WorkingDays;
use App\Modules\People\Models\Staff;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * The office marks a staff member's day (plan D1, staff.attendance.mark): present, absent or on leave, for today or an
 * earlier working day of theirs (WorkingDays, design 2026-12-18: a school day, and for someone who works during student
 * breaks a students-away weekday too, by the switch as it stood on that day, read under the staff row lock taken here). The day's one row is written or changed with source `office` and who marked it; a check-in time
 * already on it is kept (T34), so a day put back to present still shows when they came in. Audited (the model is
 * Auditable). It never touches the leave ledger: an office leave mark takes no days from a balance.
 *
 * Every writer of a person's day holds their `staff` row FOR UPDATE first (T134), as CheckIn and an approval do, so a
 * mark and a check-in run one after the other and never meet the unique key.
 *
 * Two marks are refused under that lock. Absent or leave on a day of approved leave (T216): the leave decides the day
 * over any row but present, so the mark would show nowhere and would stop the person checking in. And absent or leave
 * over a check-in the caller was not shown ($shownPresent false, review Minor 1): the board was drawn before they came
 * in, so the office is told when they did, and the second press, from the redrawn row, goes through (T34).
 */
final readonly class MarkStaffDay
{
    public function __construct(private CurrentSchool $current, private SchoolClock $clock, private WorkingDays $working, private StaffDayStatuses $statuses) {}

    /**
     * @param  bool  $shownPresent  whether the caller was shown the day as present (so knows of a check-in on it)
     *
     * @throws FieldError day: a day after today, or not a working day of theirs; staff: archived, not joined by the day, on
     *                    approved leave that day, or checked in since the caller looked
     */
    public function handle(Staff $staff, CarbonImmutable $day, StaffDayStatus $status, bool $shownPresent): StaffAttendanceDay
    {
        $this->current->require();
        $access = AccessContext::requireUser();
        if (! $access->can(LeavePermission::ATTENDANCE_MARK)) {
            throw new AuthorizationException;
        }

        $date = $day->toDateString();
        if ($date > $this->clock->today()->toDateString()) {
            throw new FieldError('day', 'staff_attendance.day_ahead');
        }

        return DB::transaction(function () use ($staff, $date, $status, $access, $shownPresent): StaffAttendanceDay {
            // The person as they are now, under their lock: not archived, and joined by the day (T210). The board
            // lists neither, so only a crafted call meets these.
            $locked = Staff::query()->whereKey($staff->id)->lockForUpdate()->firstOrFail();
            if (! $this->working->isWorkingDay($locked->id, CarbonImmutable::parse($date))) {
                throw new FieldError('day', 'staff_attendance.not_a_school_day');
            }
            if ($locked->archived_at !== null) {
                throw new FieldError('staff', 'staff_attendance.staff_archived');
            }
            if ($locked->joined_on !== null && $date < $locked->joined_on->toDateString()) {
                throw new FieldError('staff', 'staff_attendance.before_joining');
            }
            $away = $status !== StaffDayStatus::Present;
            if ($away && $this->statuses->onApprovedLeave($staff->id, CarbonImmutable::parse($date))) {
                throw new FieldError('staff', 'staff_attendance.on_approved_leave', ['name' => $locked->name]);
            }

            $row = StaffAttendanceDay::query()->where('staff_id', $staff->id)->where('date', $date)->first();
            $checkedIn = $row?->source === StaffDaySource::CheckIn ? $row->checked_in_at : null;
            if ($away && ! $shownPresent && $checkedIn !== null) {
                throw new FieldError('staff', 'staff_attendance.checked_in_since', ['name' => $locked->name, 'time' => $this->clock->local($checkedIn)->format('H:i')]);
            }
            $mark = ['status' => $status, 'source' => StaffDaySource::Office, 'marked_by_user_id' => $access->userId];

            if ($row === null) {
                return StaffAttendanceDay::query()->create(['staff_id' => $staff->id, 'date' => $date, ...$mark]);
            }
            $row->update($mark);

            return $row;
        });
    }
}
