<?php

declare(strict_types=1);

namespace App\Modules\Leave\Http\Api\V1;

use App\Modules\Leave\Actions\CheckIn;
use App\Modules\Leave\Http\Api\V1\Resources\MyMonthResource;
use App\Modules\Leave\Http\Api\V1\Resources\StaffDayResource;
use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Queries\StaffDayStatuses;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A staff member's own days from the app (plan L3): checking in for today, and their month. Every staff role holds
 * the permission, a custom one included (T37); a caller with no staff record here answers 403 `leave.not_staff`.
 */
#[Group('Staff attendance')]
final class StaffAttendanceController
{
    /**
     * Check in for today.
     *
     * Records the server's time, on a working day of yours only: a school day, and, if your staff record says you work
     * during student breaks, a school weekday when students are away too (never a holiday for everyone). A second check-in the same day answers that day unchanged, so
     * no `Idempotency-Key` is needed. Coming in on a day of approved leave turns its leave mark into present; a day
     * the office has marked absent or on leave is refused until the office changes it (the detail names the mark).
     *
     * @param  School  $school  bound by the route (the tenant middleware has already made it current)
     *
     * @throws Problem 403 leave.not_staff
     * @throws Problem 409 staff_attendance.already_marked
     * @throws Problem 422 staff_attendance.not_a_school_day
     */
    #[Response(200, 'The day, checked in (the first check-in when it is a second one).', type: "array{data: array{day: string, status: 'present', source: 'check_in'|'office'|'leave_approval', checked_in_at: string|null}}")]
    public function checkIn(School $school, Request $request, CheckIn $checkIn): JsonResponse
    {
        // 200 whether the row was made now or by an earlier tap: the same day either way (T33).
        return (new StaffDayResource($checkIn->handle()))->response($request)->setStatusCode(200);
    }

    /**
     * My attendance.
     *
     * Today, every day of `month` (YYYY-MM; this month when left out, never a later one) with its status, and how
     * many of your working days in it so far were present, on leave, absent and not marked. `school_day` is the
     * students' school day, as before. `working_day` is true on a working day of yours: a school day, and a
     * students-away weekday too from the day your staff record says you work during student breaks. A status is null
     * on a day that is not a working day of yours and has no mark, on a day still to come, and before the day you
     * joined.
     *
     * @param  School  $school  bound by the route (the tenant middleware has already made it current)
     *
     * @response array{data: array{today: array{day: string, school_day: bool, working_day: bool, status: 'present'|'leave'|'absent'|'not_marked'|null, source: 'check_in'|'office'|'leave_approval'|null, checked_in_at: string|null}, days: list<array{day: string, school_day: bool, working_day: bool, status: 'present'|'leave'|'absent'|'not_marked'|null}>, counts: array{present: int, leave: int, absent: int, not_marked: int}}}
     *
     * @throws Problem 403 leave.not_staff
     * @throws Problem 422 validation.failed
     */
    #[QueryParameter('month', 'YYYY-MM, this month or an earlier one (this month when left out).', type: 'string')]
    public function me(School $school, Request $request, StaffDayStatuses $statuses, SchoolClock $clock): MyMonthResource
    {
        $staffId = AccessContext::require(LeavePermission::CHECK_IN)->staffId ?? throw new Problem(403, ProblemCodes::LEAVE_NOT_STAFF);
        $request->validate(['month' => ['sometimes', 'string', 'date_format:Y-m']]);

        $today = $clock->today();
        $month = $request->filled('month')
            ? CarbonImmutable::createFromFormat('!Y-m', $request->string('month')->toString(), $today->getTimezone())
            : null;
        $month ??= $today->startOfMonth();
        if ($month->greaterThan($today)) {
            throw new FieldError('month', 'staff_attendance.month_ahead');
        }

        $days = $statuses->forStaff($staffId, $month, $month->endOfMonth());

        return new MyMonthResource([
            'today' => $statuses->forStaff($staffId, $today, $today)[0],
            'days' => $days,
            'counts' => $statuses->counts($days),
        ]);
    }
}
