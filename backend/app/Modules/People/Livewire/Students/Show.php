<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Actions\ChangeSection;
use App\Modules\People\Authorization\HealthAccess;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\People\Questionnaires\Definition;
use App\Modules\People\StudentStatus;
use App\Modules\People\Support\ChangeableEnrolment;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/students/{student}`: the student's record to read, in the form's sections as tabs, for anyone who may view
 * students (principal and facilitator read; a manager also gets Edit). The CID and passport number show only to
 * those who may edit the student; the allergy badge (that a note exists, never what it says) to every viewer (owner decision O25). Nothing
 * here says whether the student or a guardian has a login.
 *
 * The Questionnaire tab (QuestionnaireParts) shows the parts the viewer may see. No answer is component state: each
 * render reads the partnership and profile answers it shows. The health part starts closed; openHealth() reads it
 * through HealthAccess (refused unless allowed, audited once) for that one render, and is never kept, so the next
 * update shows the part closed again and nothing is re-read without asking.
 */
#[Layout('ui::layouts.school')]
class Show extends Component
{
    use QuestionnaireParts, RequiresPermission, StudentRecordFields;

    public const array TABS = ['student', 'previous', 'parents', 'address', 'emergency', 'office', 'questionnaire'];

    #[Locked]
    public string $recordId = '';

    #[Url]
    public string $tab = 'student';

    /**
     * The health answers opened in this request (section => question => answer); not a public property, so never
     * in the state sent to the browser, and gone by the next update.
     *
     * @var array<array-key, mixed>|null
     */
    private ?array $shownHealth = null;

    public function mount(Student $student): void
    {
        $this->requirePermission('people.student.view');
        $this->recordId = $student->id;
        $this->fillRecord($student);

        // The state goes to the browser with the page: identity numbers only to those who may edit the student.
        if (! $this->may('people.student.manage')) {
            $this->forgetIdentityNumbers();
        }
    }

    /** Opens the health part for this render: refused unless HealthAccess allows; the read is audited. */
    public function openHealth(): void
    {
        $this->requirePermission('people.student.view');

        $student = Student::query()->whereKey($this->recordId)->firstOrFail();
        abort_unless(self::mayHealth($student), 403);

        $this->shownHealth = app(HealthAccess::class)->read($student)[Definition::current()->key()] ?? [];
    }

    /** Closes the health part (it holds nothing to drop: the next render shows it closed). */
    public function closeHealth(): void
    {
        $this->shownHealth = null;
    }

    /**
     * The questionnaire tab: the parts the viewer may see, to read, and the response's own fields.
     *
     * @return array{parts: list<array{key: string, label: string, state: string, sections: list<array{label: string, questions: list<array{name: string, label: string, kind: string, options: array<string, string>, shown: string}>}>}>, details: list<array{name: string, label: string, kind: string, shown: string}>}
     */
    private function questionnaireTab(Student $student): array
    {
        $response = self::storedResponse($student->id);
        $health = match (true) {
            $this->shownHealth !== null => 'open',
            self::mayHealth($student) => 'closed',
            default => null,
        };

        return [
            'parts' => self::questionnaireView($this->answerParts(), $response === null ? [] : $response->answers, $health, $this->shownHealth ?? [], editable: false),
            'details' => self::detailsView(self::detailState($response), editable: false),
        ];
    }

    /**
     * The student's enrolments, newest year first: year, class, section (today's placement, or the last) and status.
     *
     * @return list<array{year: string, class: string, section: string, status: string}>
     */
    private function enrolments(): array
    {
        $today = app(SchoolClock::class)->today()->toDateString();
        $rows = [];

        $enrolments = Enrolment::query()->where('student_id', $this->recordId)->where('status', '!=', EnrolmentStatus::Void)
            ->with(['academicYear', 'schoolClass', 'placements.section'])->get()
            ->sortByDesc(fn (Enrolment $enrolment): string => $enrolment->academicYear->starts_on->toDateString());

        foreach ($enrolments as $enrolment) {
            $placements = $enrolment->placements->sortBy(fn ($placement): string => $placement->starts_on->toDateString());
            $placement = $placements->first(fn ($p): bool => $p->starts_on->toDateString() <= $today && ($p->ends_on === null || $p->ends_on->toDateString() >= $today))
                ?? $placements->last();

            $rows[] = [
                'year' => $enrolment->academicYear->name,
                'class' => $enrolment->schoolClass->name ?? '',
                'section' => $placement?->section->name ?? '',
                'status' => (string) __('people.students.enrolment_status.'.$enrolment->status->value),
            ];
        }

        return $rows;
    }

    public function render(): View
    {
        $student = Student::query()->whereKey($this->recordId)->firstOrFail();
        $tab = in_array($this->tab, self::TABS, true) ? $this->tab : 'student';
        $managers = $this->may('people.student.manage');
        $name = $student->first_name.' '.$student->last_name;
        $school = app(CurrentSchool::class)->require();

        return view('people::livewire.student-show', [
            'name' => $name,
            'student' => $student,
            'current' => $tab,
            'sectionLabels' => self::sectionLabels(),
            'statusLabel' => (string) __($student->status === StudentStatus::Active ? 'people.students.status.active' : 'people.students.status.left'),
            'tabs' => self::TABS,
            'summary' => [$tab => $this->summary($managers)[$tab] ?? []],
            'enrolments' => $tab === 'office' ? $this->enrolments() : [],
            'questionnaire' => $tab === 'questionnaire' ? $this->questionnaireTab($student) : null,
            'allergy' => $student->hasAllergyNote(),
            'editUrl' => $managers ? route('people.students.edit', ['school' => $school, 'student' => $student, 'tab' => $tab]) : null,
            // A section change for a manager, when the student is in a section they may change (a closed year's: O18).
            'changeSectionUrl' => $managers && $tab === 'office' && ($changeable = ChangeableEnrolment::of($student->id)) !== null && app(ChangeSection::class)->mayChangeIn($changeable)
                ? route('people.students.change-section', ['school' => $school, 'student' => $student]) : null,
            'backUrl' => route('people.students', ['school' => $school]),
        ])->title($name);
    }
}
