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
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * The signed-in staff member checks in for today from the app (plan L3, T33), at the server's time, on a working day
 * of theirs (WorkingDays, design 2026-12-18: a school day, and for someone who works during student breaks a
 * students-away weekday too, by the switch's history, read under the staff row lock taken here) they had joined by. With no row yet the day becomes present; a day already present is answered as it is (a second
 * tap is the same day, so no Idempotency-Key); a leave mark written by an approval becomes present (they came in
 * after all); a mark the office wrote, absent or leave, refuses until the office changes it, unless approved leave
 * covers today: every screen then shows the leave, not the office's row, so the row must not stop them (review I1).
 *
 * Every writer of a person's day holds their `staff` row FOR UPDATE first (as the leave ledger does), so two taps, or
 * a tap and the office's mark, run one after the other and never meet the unique key.
 */
final readonly class CheckIn
{
    public function __construct(private CurrentSchool $current, private SchoolClock $clock, private WorkingDays $working, private StaffDayStatuses $statuses) {}

    /**
     * @throws Problem 403 leave.not_staff when the caller holds staff.attendance.check_in but has no staff record here
     *                 (over the API the route's permission answers first, so a parent or a student without it gets
     *                 403 school.forbidden instead)
     * @throws Problem 422 staff_attendance.not_a_school_day on a day that is not a working day of theirs, also on a day
     *                 before they joined (T221)
     * @throws Problem 409 staff_attendance.already_marked
     */
    public function handle(): StaffAttendanceDay
    {
        $this->current->require();
        // Who is asking comes first: someone with no staff record is told so, whatever they hold.
        $access = AccessContext::requireUser();
        $staffId = $access->staffId ?? throw new Problem(403, ProblemCodes::LEAVE_NOT_STAFF);
        if (! $access->can(LeavePermission::CHECK_IN)) {
            throw new AuthorizationException;
        }

        $today = $this->clock->today();

        return DB::transaction(function () use ($staffId, $today): StaffAttendanceDay {
            $staff = Staff::query()->whereKey($staffId)->lockForUpdate()->firstOrFail();
            if (! $this->working->isWorkingDay($staff->id, $today) || ($staff->joined_on !== null && $today->toDateString() < $staff->joined_on->toDateString())) {
                throw new Problem(422, ProblemCodes::STAFF_ATTENDANCE_NOT_A_SCHOOL_DAY);
            }

            $day = StaffAttendanceDay::query()->where('staff_id', $staffId)->where('date', $today->toDateString())->first();
            $checkedIn = ['status' => StaffDayStatus::Present, 'source' => StaffDaySource::CheckIn, 'checked_in_at' => $this->clock->now(), 'marked_by_user_id' => null];

            if ($day === null) {
                return StaffAttendanceDay::query()->create(['staff_id' => $staffId, 'date' => $today->toDateString(), ...$checkedIn]);
            }
            if ($day->status === StaffDayStatus::Present) {
                return $day;
            }
            if ($day->source === StaffDaySource::LeaveApproval || $this->statuses->onApprovedLeave($staffId, $today)) {
                $day->update($checkedIn);

                return $day;
            }

            throw new Problem(409, ProblemCodes::STAFF_ATTENDANCE_ALREADY_MARKED, replace: ['mark' => __('staff_attendance.mark.'.$day->status->value)]);
        });
    }
}
