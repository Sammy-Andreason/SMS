<?php

declare(strict_types=1);

namespace App\Modules\Discipline\Http\Api\V1;

use App\Modules\Discipline\Actions\AcknowledgeNote;
use App\Modules\Discipline\DisciplinePermission;
use App\Modules\Discipline\Http\Api\V1\Resources\NoteResource;
use App\Modules\Discipline\Models\DisciplineNote;
use App\Modules\Discipline\Queries\NoteVisibility;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\CursorPage;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Tenancy\Models\School;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Discipline notes in the family's apps: a parent's view of their child's notes, and a student's of their own. */
#[Group('Discipline')]
final class ChildNotesController
{
    /**
     * My child's discipline notes.
     *
     * The notes about the child, newest first, withdrawn ones included (shown as withdrawn). A student who is not one
     * of my current children is not found, as on the other `children/{student}` routes (S230).
     *
     * @throws Problem 404 resource.not_found
     *
     * @response array{data: list<array{id: string, student_id: string, student_name: string, author_staff_id: string, author_name: string, day: string, category: string, category_label: string, what_happened: string, action_taken: string, action_taken_label: string, severity: string, read_by_parents_at: string|null, parent_reply: string|null, withdrawn: bool, withdrawn_at: string|null, withdraw_reason: string|null, created_at: string}>, meta: array{next_cursor: string|null}}
     */
    #[QueryParameter('limit', 'How many to return: 50 unless given, at most 100.', type: 'int')]
    #[QueryParameter('cursor', 'The `meta.next_cursor` of the page before; none for the first page.', type: 'string')]
    public function index(Request $request, School $school, Student $student): JsonResponse
    {
        $access = AccessContext::require(DisciplinePermission::NOTE_VIEW_CHILD);
        if (NoteVisibility::guardianOf($student->id, $access->guardianIds) === null) {
            throw new Problem(404, ProblemCodes::RESOURCE_NOT_FOUND);
        }

        $query = NoteVisibility::withNames(NoteVisibility::forFamily($access))->where('discipline_notes.student_id', $student->id);

        return CursorPage::respond($query, $request, NoteResource::class, newestFirst: true);
    }

    /**
     * I have read this note.
     *
     * Once per note, by any of the child's guardians, with at most one reply. The author is told. Needs an
     * `Idempotency-Key`.
     *
     * @throws Problem 404 resource.not_found
     * @throws Problem 409 discipline.already_acknowledged
     * @throws Problem 409 discipline.withdrawn
     * @throws Problem 422 validation.failed
     */
    #[BodyParameter('reply', 'An optional reply, up to 1,000 characters.', type: 'string')]
    public function acknowledge(Request $request, School $school, Student $student, DisciplineNote $note, AcknowledgeNote $acknowledge): NoteResource
    {
        if ($note->student_id !== $student->id) {
            throw new Problem(404, ProblemCodes::RESOURCE_NOT_FOUND);
        }

        $reply = $request->input('reply');
        $acknowledge->handle($note, is_string($reply) ? $reply : null);

        return new NoteResource($note);
    }

    /**
     * My own discipline notes.
     *
     * The signed-in student's notes, newest first, withdrawn ones included.
     *
     * @response array{data: list<array{id: string, student_id: string, student_name: string, author_staff_id: string, author_name: string, day: string, category: string, category_label: string, what_happened: string, action_taken: string, action_taken_label: string, severity: string, read_by_parents_at: string|null, parent_reply: string|null, withdrawn: bool, withdrawn_at: string|null, withdraw_reason: string|null, created_at: string}>, meta: array{next_cursor: string|null}}
     */
    #[QueryParameter('limit', 'How many to return: 50 unless given, at most 100.', type: 'int')]
    #[QueryParameter('cursor', 'The `meta.next_cursor` of the page before; none for the first page.', type: 'string')]
    public function mine(Request $request): JsonResponse
    {
        $access = AccessContext::require(DisciplinePermission::NOTE_VIEW_SELF);
        $query = NoteVisibility::withNames(DisciplineNote::query())
            ->whereIn('discipline_notes.student_id', $access->studentId === null ? [] : [$access->studentId]);

        return CursorPage::respond($query, $request, NoteResource::class, newestFirst: true);
    }
}
