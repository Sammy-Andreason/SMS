<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Http\Api\V1;

use App\Modules\Attendance\Actions\AskChildLeave;
use App\Modules\Attendance\Actions\CancelChildLeave;
use App\Modules\Attendance\AttendancePermission;
use App\Modules\Attendance\Http\Api\V1\Resources\ChildLeaveResource;
use App\Modules\Attendance\Models\ChildLeaveRequest;
use App\Modules\Attendance\Queries\ChildGuardians;
use App\Modules\People\Models\Student;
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
 * A parent's leave requests for their own child (S34). A child the caller is not a current guardian of answers 404,
 * as if it did not exist.
 */
#[Group('Child leave')]
final class ChildLeaveController
{
    /**
     * My child's leave requests.
     *
     * Every request for the child, asked by any of their guardians, newest first: a page of `limit` (default 50, at
     * most 100) with `meta.next_cursor` for older ones.
     *
     * @param  School  $school  bound by the route (the tenant middleware has already made it current)
     *
     * @response array{data: list<array{id: string, student_id: string, student_name: string|null, section_id: string, section_label: string|null, first_day: string, last_day: string, school_days: int, reason: string, note: string|null, status: string, asked_by: string|null, asked_at: string, answered_by: string|null, answered_at: string|null, answer_note: string|null}>, meta: array{next_cursor: string|null}}
     *
     * @throws Problem 404 resource.not_found
     */
    #[QueryParameter('limit', 'How many to return: 50 unless given, at most 100.', type: 'int')]
    #[QueryParameter('cursor', 'The `meta.next_cursor` of the page before; none for the first page.', type: 'string')]
    public function index(School $school, Student $student, Request $request, ChildGuardians $guardians): JsonResponse
    {
        $guardians->require(AccessContext::require(AttendancePermission::CHILD_LEAVE_REQUEST), $student);

        $query = ChildLeaveRequest::query()->where('student_id', $student->id)->with(ChildLeaveResource::RELATIONS);

        return CursorPage::respond($query, $request, ChildLeaveResource::class, newestFirst: true);
    }

    /**
     * Ask leave for my child.
     *
     * One or more school days from today up to 90 days ahead. The ends are trimmed to school days (weekends and
     * closures), at least one must be left, and `school_days` counts them. Reason `other` needs a `note` (at most 500
     * characters). Days overlapping a waiting or accepted request of the child are refused with 409
     * `child_leave.overlaps`, whose `overlapping` names that request (`id`, `first_day`, `last_day`). The roll-call
     * taker of the child's section on the first day is told. Send a client `id` (UUIDv7): the same id again answers
     * the stored request with 200, whatever the body; 201 when made.
     *
     * @param  School  $school  bound by the route (the tenant middleware has already made it current)
     *
     * @throws Problem 404 resource.not_found
     * @throws Problem 409 resource.id_conflict
     * @throws Problem 409 child_leave.overlaps
     * @throws Problem 422 child_leave.start_in_past
     * @throws Problem 422 child_leave.too_far_ahead
     * @throws Problem 422 child_leave.no_school_day
     * @throws Problem 422 child_leave.note_required
     */
    #[Response(201, 'The new request.', type: 'array{data: array{id: string, student_id: string, student_name: string|null, section_id: string, section_label: string|null, first_day: string, last_day: string, school_days: int, reason: string, note: string|null, status: string, asked_by: string|null, asked_at: string, answered_by: string|null, answered_at: string|null, answer_note: string|null}}')]
    #[Response(200, 'A retry with an id already used for this child: that request, unchanged.', type: 'array{data: array{id: string, student_id: string, student_name: string|null, section_id: string, section_label: string|null, first_day: string, last_day: string, school_days: int, reason: string, note: string|null, status: string, asked_by: string|null, asked_at: string, answered_by: string|null, answered_at: string|null, answer_note: string|null}}')]
    public function store(School $school, Student $student, Request $request, AskChildLeave $ask): JsonResponse
    {
        $request->validate([
            'id' => ['nullable', 'uuid'],
            // Y-m-d.
            'first_day' => ['required', 'date_format:Y-m-d'],
            // Y-m-d, on or after first_day.
            'last_day' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'in:sick,family,other'],
            'note' => ['nullable', 'string', 'max:'.AskChildLeave::NOTE_MAX],
        ]);

        $leave = $ask->handle($student, $request->only(['id', 'first_day', 'last_day', 'reason', 'note']));

        return (new ChildLeaveResource($leave))->response($request)->setStatusCode($leave->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Cancel my child's leave request.
     *
     * Only while it is waiting; any current guardian of the child may. Needs an `Idempotency-Key`.
     *
     * @param  School  $school  bound by the route (the tenant middleware has already made it current)
     *
     * @throws Problem 404 resource.not_found
     * @throws Problem 409 child_leave.not_waiting
     */
    public function cancel(School $school, Student $student, ChildLeaveRequest $leaveRequest, CancelChildLeave $cancel): ChildLeaveResource
    {
        if ($leaveRequest->student_id !== $student->id) {
            throw new Problem(404, ProblemCodes::RESOURCE_NOT_FOUND);
        }

        $cancel->handle($leaveRequest);

        return new ChildLeaveResource($leaveRequest->refresh());
    }
}
