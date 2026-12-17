<?php

declare(strict_types=1);

namespace App\Modules\Overview\Http\Api\V1;

use App\Modules\Overview\Actions\DecideLeaveRequest;
use App\Modules\Overview\Http\Api\V1\Resources\LeaveRequestResource;
use App\Modules\Overview\Queries\LeaveRequestFeed;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Tenancy\Models\School;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Staff leave approvals in the principal's app (G3): the requests waiting for the caller's decision (never their own)
 * and those decided, one request, and approve or reject. It reads and decides through Overview's LeaveRequestFeed and
 * DecideLeaveRequest only, which wrap Part 2's LeaveApprovals (P38); Part 2's refusals reach the app with their codes.
 * A request is named by its id in the query (`id`) or the body (`request_id`), never the path (P140): a request of
 * another school, or no request, answers 404.
 */
#[Group('Principal')]
final class LeaveRequestsController
{
    /** How many decided requests the list shows (P31). */
    public const int DECIDED_LIMIT = 50;

    /**
     * Staff leave requests.
     *
     * `status=waiting` (the default): every request waiting for my decision, never my own, the oldest first day first.
     * `status=decided`: the last 50 approved or rejected, the newest decision first. Each with the leave type's balance
     * and who else is on leave on its days. One page: `meta.next_cursor` is always null.
     *
     * @param  School  $school  bound by the route (the tenant middleware has already made it current)
     *
     * @response array{data: list<array{id: string, staff_id: string, staff_name: string, position: string|null, leave_type: string, first_day: string, last_day: string, half_day: bool, days: string, reason: string, asked_at: string, status: 'waiting'|'approved'|'rejected'|'cancelled', decided_by: string|null, decided_at: string|null, decision_note: string|null, balance: array{entitled: string, used: string, waiting: string, left_if_approved: string}, also_on_leave: list<string>}>, meta: array{next_cursor: null}}
     */
    #[QueryParameter('status', '`waiting` (the default) or `decided`.', type: 'string')]
    public function index(School $school, Request $http, LeaveRequestFeed $feed): JsonResponse
    {
        $http->validate(['status' => ['sometimes', 'string', 'in:waiting,decided']]);
        $rows = $http->query('status', 'waiting') === 'decided' ? $feed->decided(self::DECIDED_LIMIT) : $feed->waiting();

        return new JsonResponse([
            'data' => array_map(fn (array $row): array => (new LeaveRequestResource($row))->toArray($http), $rows),
            'meta' => ['next_cursor' => null],
        ]);
    }

    /**
     * Staff leave request.
     *
     * One request of this school, by its `id`, with the leave type's balance and who else is on leave on its days.
     *
     * @param  School  $school  bound by the route (the tenant middleware has already made it current)
     *
     * @response array{data: array{id: string, staff_id: string, staff_name: string, position: string|null, leave_type: string, first_day: string, last_day: string, half_day: bool, days: string, reason: string, asked_at: string, status: 'waiting'|'approved'|'rejected'|'cancelled', decided_by: string|null, decided_at: string|null, decision_note: string|null, balance: array{entitled: string, used: string, waiting: string, left_if_approved: string}, also_on_leave: list<string>}}
     *
     * @throws Problem 404 resource.not_found
     */
    public function show(School $school, Request $http, LeaveRequestFeed $feed): LeaveRequestResource
    {
        // The request's id.
        $http->validate(['id' => ['required', 'string']]);
        $id = $http->query('id');

        return new LeaveRequestResource((is_string($id) ? $feed->find($id) : null) ?? throw new Problem(404, ProblemCodes::RESOURCE_NOT_FOUND));
    }

    /**
     * Approve staff leave.
     *
     * Only while it waits, never my own, and only within the staff member's balance. Its days are taken from the
     * balance; a request covering today marks today as leave unless they are already present; the staff member is
     * told. `request_id` names it; optional `note` (at most 500 characters). Needs an `Idempotency-Key`.
     *
     * @param  School  $school  bound by the route (the tenant middleware has already made it current)
     *
     * @response array{data: array{id: string, staff_id: string, staff_name: string, position: string|null, leave_type: string, first_day: string, last_day: string, half_day: bool, days: string, reason: string, asked_at: string, status: 'waiting'|'approved'|'rejected'|'cancelled', decided_by: string|null, decided_at: string|null, decision_note: string|null, balance: array{entitled: string, used: string, waiting: string, left_if_approved: string}, also_on_leave: list<string>}}
     *
     * @throws Problem 404 resource.not_found
     * @throws Problem 403 leave.request.not_yours_to_decide
     * @throws Problem 409 leave.request.not_waiting
     * @throws Problem 409 leave.request.over_balance
     */
    public function approve(School $school, Request $http, DecideLeaveRequest $decide): LeaveRequestResource
    {
        $http->validate(
            ['request_id' => ['required', 'string'], 'note' => ['nullable', 'string', 'max:'.DecideLeaveRequest::NOTE_MAX]],
            ['note.max' => (string) __('overview.leave.note_too_long')],
        );

        return new LeaveRequestResource($decide->handle(self::requestId($http), true, self::note($http)));
    }

    /**
     * Reject staff leave.
     *
     * Only while it waits, never my own. The balance is unchanged; the staff member is told, with the reason. `note`
     * is required: the reason, 3 to 500 characters. `request_id` names it. Needs an `Idempotency-Key`.
     *
     * @param  School  $school  bound by the route (the tenant middleware has already made it current)
     *
     * @response array{data: array{id: string, staff_id: string, staff_name: string, position: string|null, leave_type: string, first_day: string, last_day: string, half_day: bool, days: string, reason: string, asked_at: string, status: 'waiting'|'approved'|'rejected'|'cancelled', decided_by: string|null, decided_at: string|null, decision_note: string|null, balance: array{entitled: string, used: string, waiting: string, left_if_approved: string}, also_on_leave: list<string>}}
     *
     * @throws Problem 404 resource.not_found
     * @throws Problem 403 leave.request.not_yours_to_decide
     * @throws Problem 409 leave.request.not_waiting
     */
    public function reject(School $school, Request $http, DecideLeaveRequest $decide): LeaveRequestResource
    {
        $http->validate(
            ['request_id' => ['required', 'string'], 'note' => ['required', 'string', 'min:'.DecideLeaveRequest::REJECT_NOTE_MIN, 'max:'.DecideLeaveRequest::NOTE_MAX]],
            ['note.*' => (string) __('overview.leave.reject_reason')],
        );

        return new LeaveRequestResource($decide->handle(self::requestId($http), false, self::note($http)));
    }

    /** The validated `request_id`; a text that is no request here finds none (404). */
    private static function requestId(Request $http): string
    {
        $id = $http->input('request_id');

        return is_string($id) ? $id : '';
    }

    private static function note(Request $http): ?string
    {
        $note = $http->input('note');

        return is_string($note) ? $note : null;
    }
}
