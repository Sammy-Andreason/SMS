<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Http\Api\V1;

use App\Modules\Attendance\Actions\AnswerChildLeave;
use App\Modules\Attendance\AttendancePermission;
use App\Modules\Attendance\Http\Api\V1\Resources\ChildLeaveResource;
use App\Modules\Attendance\LeaveStatus;
use App\Modules\Attendance\Models\ChildLeaveRequest;
use App\Modules\Attendance\Queries\ChildLeaveQueue;
use App\Modules\Attendance\Queries\RollCallTaker;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\CursorPage;
use App\Platform\Http\Problem;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The roll-call taker's child leave (S34): the waiting requests the caller may answer (their section's taker on the
 * request's first day, review Minor 4), the answered ones of the sections whose roll call the caller takes today, every
 * section's for a holder of attendance.roll_call.any (the principal), and their answers.
 */
#[Group('Child leave')]
final class LeaveQueueController
{
    /**
     * Child leave to answer.
     *
     * `status=waiting` (the default): the requests still waiting that I may answer, oldest asked first: those of a
     * section whose roll call I take on the request's first day. `status=answered`: those accepted or declined, newest
     * first, of the sections whose roll call I take today. Every section's when I may take any section's roll call. A page of `limit` (default 50, at most 100) with `meta.next_cursor`.
     *
     * @response array{data: list<array{id: string, student_id: string, student_name: string|null, section_id: string, section_label: string|null, first_day: string, last_day: string, school_days: int, reason: string, note: string|null, status: string, asked_by: string|null, asked_at: string, answered_by: string|null, answered_at: string|null, answer_note: string|null}>, meta: array{next_cursor: string|null}}
     */
    #[QueryParameter('status', '`waiting` (the default) or `answered`.', type: 'string')]
    #[QueryParameter('limit', 'How many to return: 50 unless given, at most 100.', type: 'int')]
    #[QueryParameter('cursor', 'The `meta.next_cursor` of the page before; none for the first page.', type: 'string')]
    public function index(Request $request, RollCallTaker $rollCall, ChildLeaveQueue $queue, SchoolClock $clock): JsonResponse
    {
        $request->validate(['status' => ['sometimes', 'string', 'in:waiting,answered']]);
        $access = AccessContext::require(AttendancePermission::CHILD_LEAVE_DECIDE);
        $waiting = $request->query('status', 'waiting') === 'waiting';

        $query = ChildLeaveRequest::query()
            ->whereIn('status', $waiting ? [LeaveStatus::Waiting] : [LeaveStatus::Accepted, LeaveStatus::Declined])
            ->with(ChildLeaveResource::RELATIONS);
        $staffId = $access->staffId;
        if (! $access->can(AttendancePermission::ROLL_CALL_ANY) && $waiting) {
            $query->whereKey($staffId === null ? [] : $queue->waitingFor($staffId));
        } elseif (! $access->can(AttendancePermission::ROLL_CALL_ANY)) {
            $query->whereIn('section_id', $staffId === null ? [] : $rollCall->sectionsFor($staffId, $clock->today())->map(fn (Section $section): string => $section->id)->all());
        }

        return CursorPage::respond($query, $request, ChildLeaveResource::class, newestFirst: ! $waiting);
    }

    /**
     * Accept a child's leave.
     *
     * Only the roll-call taker of the request's section on its first day, or someone who may take any section's roll
     * call; only while waiting. The family is told. The child's `absent` morning marks on the leave's days up to today
     * become `leave` (S240), except on a day past the review window or in a finalised month; a morning roll call made
     * later marks the child on leave. Optional `note` (at most 500 characters). Needs an `Idempotency-Key`.
     *
     * @param  School  $school  bound by the route (the tenant middleware has already made it current)
     *
     * @throws Problem 403 child_leave.not_yours_to_answer
     * @throws Problem 409 child_leave.not_waiting
     */
    public function accept(School $school, ChildLeaveRequest $leaveRequest, Request $request, AnswerChildLeave $answer): ChildLeaveResource
    {
        $request->validate(['note' => ['nullable', 'string', 'max:'.AnswerChildLeave::NOTE_MAX]]);

        return $this->answer($leaveRequest, $request, $answer, true);
    }

    /**
     * Decline a child's leave.
     *
     * As accepting: only the roll-call taker of the request's section on its first day, or someone who may take any
     * section's roll call; only while waiting. The family is told. Optional `note` (at most 500 characters). Needs an
     * `Idempotency-Key`.
     *
     * @param  School  $school  bound by the route (the tenant middleware has already made it current)
     *
     * @throws Problem 403 child_leave.not_yours_to_answer
     * @throws Problem 409 child_leave.not_waiting
     */
    public function decline(School $school, ChildLeaveRequest $leaveRequest, Request $request, AnswerChildLeave $answer): ChildLeaveResource
    {
        $request->validate(['note' => ['nullable', 'string', 'max:'.AnswerChildLeave::NOTE_MAX]]);

        return $this->answer($leaveRequest, $request, $answer, false);
    }

    /** Both answers validate `note` in their own body, so the API description sees it. */
    private function answer(ChildLeaveRequest $leaveRequest, Request $request, AnswerChildLeave $answer, bool $accept): ChildLeaveResource
    {
        $note = $request->input('note');

        $answer->handle($leaveRequest, $accept, is_string($note) ? $note : null);

        return new ChildLeaveResource($leaveRequest->refresh());
    }
}
