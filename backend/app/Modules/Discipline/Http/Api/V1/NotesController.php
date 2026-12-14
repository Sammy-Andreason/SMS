<?php

declare(strict_types=1);

namespace App\Modules\Discipline\Http\Api\V1;

use App\Modules\Discipline\Actions\AddNote;
use App\Modules\Discipline\Actions\WithdrawNote;
use App\Modules\Discipline\DisciplinePermission;
use App\Modules\Discipline\Http\Api\V1\Resources\NoteResource;
use App\Modules\Discipline\Models\DisciplineNote;
use App\Modules\Discipline\Queries\NoteVisibility;
use App\Modules\Discipline\Severity;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\CreatesWithClientId;
use App\Platform\Http\CursorPage;
use App\Platform\Http\FieldError;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Tenancy\Models\School;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Discipline notes in the staff app: adding one, the lists a staff member may see (NoteVisibility) and withdrawing
 * one. A note is never edited: there is no route for it (S35).
 */
#[Group('Discipline')]
final class NotesController
{
    use CreatesWithClientId;

    /**
     * Add a discipline note.
     *
     * About a student enrolled this year, dated today or the school day before; the signed-in staff member is its
     * author. The guardians and the student (with a login) are told, the class facilitator when not the author, and
     * for a serious note the principals. With the phone's `id` (UUIDv7) the author's retry answers 200 with the same
     * note and tells nobody again; anyone else's create with that id is 409 `resource.id_conflict`.
     *
     * @throws Problem 422 validation.failed
     * @throws Problem 422 discipline.day_not_allowed
     * @throws Problem 409 resource.id_conflict
     */
    #[Response(201, 'The new note.', type: 'array{id: string, student_id: string, student_name: string, author_staff_id: string, author_name: string, day: string, category: string, category_label: string, what_happened: string, action_taken: string, action_taken_label: string, severity: string, read_by_parents_at: string|null, parent_reply: string|null, withdrawn: bool, withdrawn_at: string|null, withdraw_reason: string|null, created_at: string}')]
    #[Response(200, 'A retry with an id already used here: that note, unchanged.', type: 'array{id: string, student_id: string, student_name: string, author_staff_id: string, author_name: string, day: string, category: string, category_label: string, what_happened: string, action_taken: string, action_taken_label: string, severity: string, read_by_parents_at: string|null, parent_reply: string|null, withdrawn: bool, withdrawn_at: string|null, withdraw_reason: string|null, created_at: string}')]
    #[BodyParameter('id', 'The phone\'s id for the note (UUIDv7).', type: 'string')]
    #[BodyParameter('student_id', 'The student.', required: true, type: 'string')]
    #[BodyParameter('day', 'Y-m-d: today or the last school day.', required: true, type: 'string')]
    #[BodyParameter('category', 'late, uniform, homework, disturbing, disrespect, hurting, bullying, damage, phone or other.', required: true, type: 'string')]
    #[BodyParameter('what_happened', '10 to 2,000 characters.', required: true, type: 'string')]
    #[BodyParameter('action_taken', 'spoken_to, parents_informed, detention, meeting or sent_to_principal.', required: true, type: 'string')]
    #[BodyParameter('severity', 'minor or serious.', required: true, type: 'string')]
    public function store(Request $request, AddNote $add): JsonResponse
    {
        $studentId = $request->input('student_id');
        $student = is_string($studentId) && Str::isUuid($studentId) ? Student::query()->find($studentId) : null;
        /** @var array<string, mixed> $input */
        $input = $request->only(['day', 'category', 'what_happened', 'action_taken', 'severity']);

        return Transactions::run(function () use ($request, $add, $student, $input): JsonResponse {
            // A retry is its author's: another staff member's create with that id learns nothing of the note (C1-m2).
            $id = $request->input('id');
            $existing = is_string($id) && Str::isUuid($id) ? DisciplineNote::query()->find(strtolower($id)) : null;
            if ($existing !== null && $existing->author_staff_id !== AccessContext::current()?->staffId) {
                throw new Problem(409, ProblemCodes::RESOURCE_ID_CONFLICT);
            }

            $created = null;
            $response = $this->createWithClientId($request, DisciplineNote::class, NoteResource::class, function (DisciplineNote $note) use ($add, $student, $input, &$created): void {
                $add->fill($note, $student ?? throw new FieldError('student_id', 'discipline.note.student_not_current'), $input);
                $created = $note;
            });

            // Only a note this request created is announced: a retry's 200 tells nobody again.
            if ($response->getStatusCode() === 201 && $created instanceof DisciplineNote) {
                $add->announce($created);
            }

            return $response;
        });
    }

    /**
     * The discipline notes I may see.
     *
     * Newest first. The principal sees every note; a class facilitator every note of the students of their section;
     * any other staff member the notes they wrote. `serious=1` keeps the serious ones, `unread=1` those not yet read
     * by the parents (withdrawn ones left out), `mine=1` those I wrote.
     *
     * @response array{data: list<array{id: string, student_id: string, student_name: string, author_staff_id: string, author_name: string, day: string, category: string, category_label: string, what_happened: string, action_taken: string, action_taken_label: string, severity: string, read_by_parents_at: string|null, parent_reply: string|null, withdrawn: bool, withdrawn_at: string|null, withdraw_reason: string|null, created_at: string}>, meta: array{next_cursor: string|null}}
     */
    #[QueryParameter('serious', 'With 1, only serious notes.', type: 'int')]
    #[QueryParameter('unread', 'With 1, only notes the parents have not read yet.', type: 'int')]
    #[QueryParameter('mine', 'With 1, only the notes I wrote.', type: 'int')]
    #[QueryParameter('limit', 'How many to return: 50 unless given, at most 100.', type: 'int')]
    #[QueryParameter('cursor', 'The `meta.next_cursor` of the page before; none for the first page.', type: 'string')]
    public function index(Request $request): JsonResponse
    {
        $access = AccessContext::require(DisciplinePermission::NOTE_CREATE);

        $query = NoteVisibility::withNames(NoteVisibility::for($access))
            ->when($request->boolean('serious'), fn ($q) => $q->where('discipline_notes.severity', Severity::Serious))
            ->when($request->boolean('unread'), fn ($q) => $q->whereNull('discipline_notes.acknowledged_at')->whereNull('discipline_notes.withdrawn_at'))
            ->when($request->boolean('mine'), fn ($q) => $q->whereIn('discipline_notes.author_staff_id', $access->staffId === null ? [] : [$access->staffId]));

        return CursorPage::respond($query, $request, NoteResource::class, newestFirst: true);
    }

    /**
     * A student's discipline notes.
     *
     * The notes about the student that I may see (as the list), newest first: none when I may see none of them.
     *
     * @response array{data: list<array{id: string, student_id: string, student_name: string, author_staff_id: string, author_name: string, day: string, category: string, category_label: string, what_happened: string, action_taken: string, action_taken_label: string, severity: string, read_by_parents_at: string|null, parent_reply: string|null, withdrawn: bool, withdrawn_at: string|null, withdraw_reason: string|null, created_at: string}>, meta: array{next_cursor: string|null}}
     */
    #[QueryParameter('limit', 'How many to return: 50 unless given, at most 100.', type: 'int')]
    #[QueryParameter('cursor', 'The `meta.next_cursor` of the page before; none for the first page.', type: 'string')]
    public function forStudent(Request $request, School $school, Student $student): JsonResponse
    {
        $access = AccessContext::require(DisciplinePermission::NOTE_CREATE);
        $query = NoteVisibility::withNames(NoteVisibility::for($access))->where('discipline_notes.student_id', $student->id);

        return CursorPage::respond($query, $request, NoteResource::class, newestFirst: true);
    }

    /**
     * Withdraw a discipline note.
     *
     * Its author or the principal, with a reason. The note stays, shown as withdrawn, and the family is told. Needs an
     * `Idempotency-Key`. A note the caller may not see answers 404; one they see but did not write, 403.
     *
     * @throws Problem 403 discipline.not_yours
     * @throws Problem 404 resource.not_found
     * @throws Problem 409 discipline.withdrawn
     * @throws Problem 422 validation.failed
     */
    #[BodyParameter('reason', 'Why it is withdrawn, up to 255 characters.', required: true, type: 'string')]
    public function withdraw(Request $request, School $school, DisciplineNote $note, WithdrawNote $withdraw): NoteResource
    {
        $reason = $request->input('reason');
        $withdraw->handle($note, is_string($reason) ? $reason : null);

        return new NoteResource($note);
    }
}
