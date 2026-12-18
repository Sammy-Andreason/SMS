<?php

declare(strict_types=1);

namespace App\Modules\Leave\Http\Api\V1;

use App\Modules\Leave\Actions\AskLeave;
use App\Modules\Leave\Actions\CancelLeave;
use App\Modules\Leave\Http\Api\V1\Resources\LeaveRequestResource;
use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Models\LeaveRequest;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\CursorPage;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Tenancy\Models\School;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in staff member's own leave requests (plan L4): asking, seeing and cancelling. Another staff member's
 * request answers 404, as if it did not exist; a caller with no staff record here answers 403 `leave.not_staff`.
 */
#[Group('Staff leave')]
final class MyLeaveController
{
    /**
     * My leave requests.
     *
     * Every request I asked, newest first: a page of `limit` (default 50, at most 100) with `meta.next_cursor` for
     * older ones.
     *
     * @param  School  $school  bound by the route (the tenant middleware has already made it current)
     *
     * @response array{data: list<array{id: string, type: array{id: string, name: string}, from_date: string, to_date: string, half_day: bool, days: float, reason: string, status: 'waiting'|'approved'|'rejected'|'cancelled', asked_at: string|null, decided_at: string|null, decided_by: string|null, decision_note: string|null}>, meta: array{next_cursor: string|null}}
     *
     * @throws Problem 403 leave.not_staff
     */
    #[QueryParameter('limit', 'How many to return: 50 unless given, at most 100.', type: 'int')]
    #[QueryParameter('cursor', 'The `meta.next_cursor` of the page before; none for the first page.', type: 'string')]
    public function index(School $school, Request $request): JsonResponse
    {
        $query = LeaveRequest::query()->where('staff_id', self::staffId())->with(LeaveRequestResource::RELATIONS);

        return CursorPage::respond($query, $request, LeaveRequestResource::class, newestFirst: true);
    }

    /**
     * Ask for leave.
     *
     * `from_date` to `to_date` (Y-m-d), or one school day with `half_day`. The request is charged to the leave year of
     * its first day, which must be this leave year or the next and opened for me; it may run over the year's start, up
     * to 366 days. School-day leave counts the school days between; calendar-day leave counts every day. The days may
     * not share a day with my waiting or approved requests, and may not be more than the balance left after my waiting
     * requests (the detail says how many are left). A `reason` is required (at most 500 characters). Someone other than
     * me must hold the right to decide leave here, else `leave.request.no_approver`. Whoever decides leave is told. Send a client `id` (UUIDv7): the same id again answers the stored request with 200, whatever the
     * body; 201 when made.
     *
     * @param  School  $school  bound by the route (the tenant middleware has already made it current)
     *
     * @throws Problem 403 leave.not_staff
     * @throws Problem 409 resource.id_conflict
     * @throws Problem 409 leave.request.year_not_open
     * @throws Problem 409 leave.request.overlaps
     * @throws Problem 409 leave.request.over_balance
     * @throws Problem 409 leave.request.no_approver
     * @throws Problem 422 leave.type_unavailable
     * @throws Problem 422 leave.request.dates_reversed
     * @throws Problem 422 leave.request.outside_leave_year
     * @throws Problem 422 leave.request.too_long
     * @throws Problem 422 leave.request.no_school_day
     * @throws Problem 422 leave.request.half_day_single_day
     */
    #[Response(201, 'The new request.', type: "array{data: array{id: string, type: array{id: string, name: string}, from_date: string, to_date: string, half_day: bool, days: float, reason: string, status: 'waiting'|'approved'|'rejected'|'cancelled', asked_at: string|null, decided_at: string|null, decided_by: string|null, decision_note: string|null}}")]
    #[Response(200, 'A retry with an id already used for one of my requests: that request, unchanged.', type: "array{data: array{id: string, type: array{id: string, name: string}, from_date: string, to_date: string, half_day: bool, days: float, reason: string, status: 'waiting'|'approved'|'rejected'|'cancelled', asked_at: string|null, decided_at: string|null, decided_by: string|null, decision_note: string|null}}")]
    public function store(School $school, Request $request, AskLeave $ask): JsonResponse
    {
        $request->validate([
            'id' => ['nullable', 'uuid'],
            'leave_type_id' => ['required', 'uuid'],
            // Y-m-d.
            'from_date' => ['required', 'date_format:Y-m-d'],
            // Y-m-d, on or after from_date.
            'to_date' => ['required', 'date_format:Y-m-d'],
            // One school day only (from_date = to_date); false when left out.
            'half_day' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'max:'.AskLeave::REASON_MAX],
        ], ['reason.*' => (string) __('leave.request.reason_required')]);

        $leave = $ask->handle($request->only(['id', 'leave_type_id', 'from_date', 'to_date', 'half_day', 'reason']));

        return (new LeaveRequestResource($leave))->response($request)->setStatusCode($leave->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * My leave request.
     *
     * One of my own requests. Another staff member's request answers 404, as if it did not exist.
     *
     * @param  School  $school  bound by the route (the tenant middleware has already made it current)
     *
     * @throws Problem 403 leave.not_staff
     * @throws Problem 404 resource.not_found
     */
    public function show(School $school, LeaveRequest $request): LeaveRequestResource
    {
        if ($request->staff_id !== self::staffId()) {
            throw new Problem(404, ProblemCodes::RESOURCE_NOT_FOUND);
        }

        return new LeaveRequestResource($request);
    }

    /**
     * Cancel my leave request.
     *
     * Only while it is waiting: decided or cancelled already is refused. Needs an `Idempotency-Key`. Another staff
     * member's request answers 404, as if it did not exist.
     *
     * @param  School  $school  bound by the route (the tenant middleware has already made it current)
     *
     * @throws Problem 403 leave.not_staff
     * @throws Problem 404 resource.not_found
     * @throws Problem 409 leave.request.not_waiting
     */
    public function cancel(School $school, LeaveRequest $request, CancelLeave $cancel): LeaveRequestResource
    {
        self::staffId();
        $cancel->handle($request);

        return new LeaveRequestResource($request->refresh());
    }

    /** The caller's staff record here, else 403 leave.not_staff. */
    private static function staffId(): string
    {
        return AccessContext::require(LeavePermission::REQUEST_CREATE)->staffId ?? throw new Problem(403, ProblemCodes::LEAVE_NOT_STAFF);
    }
}
