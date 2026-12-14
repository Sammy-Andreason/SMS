<?php

declare(strict_types=1);

namespace App\Modules\Discipline\Actions;

use App\Modules\Discipline\ActionTaken;
use App\Modules\Discipline\Category;
use App\Modules\Discipline\DisciplinePermission;
use App\Modules\Discipline\Models\DisciplineNote;
use App\Modules\Discipline\Queries\NoteVisibility;
use App\Modules\Discipline\Severity;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Modules\School\Contracts\SchoolCalendar;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Identity\SubjectKind;
use App\Platform\Notifications\AppNotice;
use App\Platform\Notifications\Contracts\Audiences;
use App\Platform\Notifications\Notifier;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Records a discipline note about a student (`discipline.note.create`, the signed-in staff member as its author), and
 * tells, in the same transaction:
 *  - the family (Audiences::familyOf: the guardians, and the student when they have a login), `discipline.note_added`;
 *  - the class facilitator of the student's current section, when not the author, `discipline.note_added`;
 *  - for a serious note, every principal but the author, `discipline.serious_note` (a principal who is also the class
 *    facilitator gets both, S213).
 * A push carries only the type, the school and the note's id (the Notifier, S9).
 *
 * Refused: a student not at the school or not enrolled this year (student_id); a day that is not a date (day); a day
 * other than today or the school day before it (422 discipline.day_not_allowed, S210); what happened under 10 or over
 * 2,000 characters, trimmed; a category, action or severity not in its list. A note is never edited after it is
 * saved (S35).
 *
 * The API creates with the phone's id (CreatesWithClientId): it calls fill() inside the trait's save, then
 * announce() only for a note it really created, so a retry tells nobody twice. handle() is fill, save, announce.
 */
final readonly class AddNote
{
    public const int MIN_LENGTH = 10;

    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private SchoolCalendar $calendar,
        private Notifier $notifier,
        private Audiences $audiences,
    ) {}

    /**
     * @param  array<string, mixed>  $input  day (Y-m-d), category, what_happened, action_taken, severity
     */
    public function handle(Student $student, array $input): DisciplineNote
    {
        return Transactions::run(function () use ($student, $input): DisciplineNote {
            $note = new DisciplineNote;
            $this->fill($note, $student, $input);
            $note->save();
            $this->announce($note);

            return $note;
        });
    }

    /**
     * Checks $input and sets the new note's fields (not its id), the author included; saves nothing.
     *
     * @param  array<string, mixed>  $input
     */
    public function fill(DisciplineNote $note, Student $student, array $input): void
    {
        $this->current->require();
        $author = AccessContext::require(DisciplinePermission::NOTE_CREATE)->staffId ?? throw new AuthorizationException;

        $enrolment = $student->currentEnrolment()->first();
        if ($student->status !== StudentStatus::Active || $enrolment?->status !== EnrolmentStatus::Active) {
            throw new FieldError('student_id', 'discipline.note.student_not_current');
        }

        $day = CarbonImmutable::parse(FieldInput::requiredDate($input['day'] ?? null, new FieldError('day', 'discipline.note.day_invalid')));
        $today = $this->clock->today();
        $lastSchoolDay = $this->calendar->previousSchoolDay($today);
        if (! $day->isSameDay($today) && ($lastSchoolDay === null || ! $day->isSameDay($lastSchoolDay))) {
            throw new Problem(422, ProblemCodes::DISCIPLINE_DAY_NOT_ALLOWED);
        }

        $length = new FieldError('what_happened', 'discipline.note.what_happened_length');
        $whatHappened = FieldInput::requiredText($input['what_happened'] ?? null, $length, FieldInput::MAX_LONG_TEXT);
        if (mb_strlen($whatHappened) < self::MIN_LENGTH) {
            throw $length;
        }

        $note->fill([
            'student_id' => $student->id,
            'author_staff_id' => $author,
            'day' => $day->toDateString(),
            'category' => FieldInput::enum($input['category'] ?? null, Category::class, new FieldError('category', 'discipline.note.category_invalid')),
            'what_happened' => $whatHappened,
            'action_taken' => FieldInput::enum($input['action_taken'] ?? null, ActionTaken::class, new FieldError('action_taken', 'discipline.note.action_taken_invalid')),
            'severity' => FieldInput::enum($input['severity'] ?? null, Severity::class, new FieldError('severity', 'discipline.note.severity_invalid')),
        ]);
    }

    /** Tells everyone a new note concerns (see the class comment). Call once, after the note is saved. */
    public function announce(DisciplineNote $note): void
    {
        $student = Student::query()->findOrFail($note->student_id);
        $author = Staff::query()->findOrFail($note->author_staff_id);
        $category = $note->category->label();
        $date = $note->day->translatedFormat('j M Y');
        $serious = $note->severity === Severity::Serious;

        foreach ($this->audiences->familyOf($student->id) as $to) {
            $self = $to->kind === SubjectKind::Student->value;
            $this->notifier->notify('discipline.note_added', $to, $this->notice(
                $note,
                $self ? __('discipline.notice.note_added.self.title')
                    : __($serious ? 'discipline.notice.note_added.serious.title' : 'discipline.notice.note_added.title', ['name' => $student->first_name]),
                $self ? __('discipline.notice.note_added.self.body', ['category' => $category, 'date' => $date])
                    : __('discipline.notice.note_added.body', ['category' => $category, 'date' => $date, 'description' => $note->what_happened]),
                'discipline.notice.note_added.subject',
            ));
        }

        $facilitator = NoteVisibility::classFacilitatorOf($student->id);
        $to = $facilitator !== null && $facilitator !== $author->id ? $this->audiences->staff($facilitator) : null;
        if ($to !== null) {
            $this->notifier->notify('discipline.note_added', $to, $this->notice(
                $note,
                __('discipline.notice.note_added.facilitator.title', ['name' => $student->fullName()]),
                __('discipline.notice.note_added.facilitator.body', ['category' => $category, 'by' => $author->name]),
                'discipline.notice.note_added.subject',
            ));
        }

        if (! $serious) {
            return;
        }

        $section = Section::query()->with('schoolClass')->find($this->sectionOf($student));
        foreach ($this->audiences->principals() as $principal) {
            if ($principal->id === $author->id) {
                continue;
            }

            $this->notifier->notify('discipline.serious_note', $principal, $this->notice(
                $note,
                __('discipline.notice.serious_note.title'),
                __('discipline.notice.serious_note.body', ['name' => $student->fullName(), 'section' => $section?->label() ?? '', 'category' => $category]),
                'discipline.notice.serious_note.subject',
            ));
        }
    }

    private function sectionOf(Student $student): ?string
    {
        // fill() found the student's current enrolment, which announce() follows.
        return $student->currentEnrolment()->with('currentPlacement')->firstOrFail()->currentPlacement?->section_id;
    }

    private function notice(DisciplineNote $note, string $title, string $body, string $subjectKey): AppNotice
    {
        return new AppNotice(
            $title,
            $body,
            DisciplineNote::TARGET_KIND,
            $note->id,
            $note->student_id,
            __($subjectKey),
        );
    }
}
