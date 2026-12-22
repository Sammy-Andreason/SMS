<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Actions\AdmitStudent;
use App\Modules\People\Admission;
use App\Modules\People\Models\Student;
use App\Modules\People\Questionnaires\QuestionnaireView;
use App\Modules\People\Questionnaires\Sensitivity;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/students/create`: adding a student, in the paper form's steps (PRD 6.1b): student, previous education, parents,
 * address, emergency contacts, class and office use, questionnaire, review and save. Each Next runs AdmitStudent's
 * check on what is filled in so far (the Actions' own rules, rolled back), Back keeps what was typed, and nothing
 * is saved until Review and save (AdmitStudent, one transaction). A refusal then opens the step of its field.
 *
 * The questionnaire step may be skipped; its answers are checked on Next and saved at the end with the rest. Its
 * health part is open at once for those who see every student's (nothing stored is read). StudentForm has the
 * rest.
 */
#[Layout('ui::layouts.school')]
class Create extends Component
{
    use RequiresPermission, StudentForm;

    /** The add form's steps, in order. */
    public const array STEPS = ['student', 'previous', 'parents', 'address', 'emergency', 'office', 'questionnaire', 'review'];

    /** The step (an index of STEPS). Moved only by next(), back() and goToStep(). */
    #[Locked]
    public int $step = 0;

    /** The furthest step reached, so the step list may jump back to any step already checked. */
    #[Locked]
    public int $reached = 0;

    /** The section the student joins, of the current or an upcoming year: a section id among sectionOptions(); any other is refused. */
    public string $section = '';

    public string $joinedOn = '';

    /** What updatedSection() moved the date joined to, said under the field until a date is typed (pilot browser test, minor 25). */
    public ?string $joinedOnMoved = null;

    /** This request's chosenSection() (not state: private). */
    private ?Section $chosen = null;

    public function mount(): void
    {
        $this->requirePermission('people.student.manage');

        $this->blankRecord();
        $this->questionnaire = QuestionnaireView::state($this->answerParts());
        $this->questionnaireDetails = QuestionnaireView::detailState(null);
        $this->healthOpen = $this->mayHealthHere();
        $this->health = $this->healthOpen ? QuestionnaireView::state([Sensitivity::Health]) : [];
        $this->joinedOn = app(SchoolClock::class)->today()->toDateString();
    }

    /** Checks the step against the Actions and moves on, or shows why not (or asks about a reused guardian). */
    public function next(): void
    {
        $this->requirePermission('people.student.manage');

        if ($this->step >= count(self::STEPS) - 1) {
            return;
        }

        $checked = $this->attempt(function (): bool {
            app(AdmitStudent::class)->check($this->admission(self::STEPS[$this->step]));

            return true;
        });

        if ($checked === true) {
            $this->step++;
            $this->reached = max($this->reached, $this->step);
        }
    }

    public function back(): void
    {
        $this->step = max(0, $this->step - 1);
        $this->resetErrorBag();
    }

    /** Jumps to a step already reached. */
    public function goToStep(int $step): void
    {
        if ($step >= 0 && $step <= $this->reached) {
            $this->step = $step;
            $this->resetErrorBag();
        }
    }

    /** Review and save. */
    public function save(): void
    {
        $this->requirePermission('people.student.manage');
        $this->admit();
    }

    /**
     * A section chosen whose year does not hold the joining date moves the date into that year (today, kept within it),
     * and says so under the date (pilot browser test, minor 25): a date typed is never changed silently.
     */
    public function updatedSection(): void
    {
        $year = $this->chosenSection()?->academicYear;

        if ($year !== null && ! $year->contains($this->joinedOn)) {
            $this->joinedOn = $year->clamp(app(SchoolClock::class)->today()->toDateString());
            $this->joinedOnMoved = (string) __('people.students.joined_on_moved', ['date' => CarbonImmutable::parse($this->joinedOn)->translatedFormat(Column::DATE_FORMAT)]);
        }
    }

    /** A date typed is the clerk's own: the note that it was moved goes. */
    public function updatedJoinedOn(): void
    {
        $this->joinedOnMoved = null;
    }

    /** O8: yes, the same person; then carries on with what was asked. */
    public function confirmReuse(): void
    {
        $this->requirePermission('people.student.manage');

        if ($this->reuseQuestion === null) {
            return;
        }

        $this->confirmedGuardians[$this->reuseQuestion['slot']] = $this->reuseQuestion['guardianId'];
        $this->reuseQuestion = null;

        self::STEPS[$this->step] === 'review' ? $this->admit() : $this->next();
    }

    public function render(): View
    {
        $current = $this->currentSection();
        $sections = in_array($current, ['office', 'review'], true) ? self::sectionOptions() : [];

        return $this->formView(__('people.students.add'), route('people.students', ['school' => app(CurrentSchool::class)->require()]), [
            'recordId' => null,
            'sections' => $sections,
            'summary' => $current === 'review' ? $this->reviewSummary($sections) : [],
            'questionnaireParts' => $current === 'questionnaire'
                ? QuestionnaireView::view($this->answerParts(), $this->questionnaire, $this->healthOpen ? 'open' : null, $this->health, editable: true)
                : [],
        ]);
    }

    protected function currentSection(): string
    {
        return self::STEPS[$this->step];
    }

    protected function openSection(string $section): void
    {
        $index = array_search($section, self::STEPS, true);
        if (is_int($index) && $index <= $this->step) {
            $this->step = $index;
        }
    }

    /** For a student not saved yet: whether the user sees every student's health part. */
    protected function mayHealthHere(): bool
    {
        return $this->healthAllowed ??= self::mayHealth(null);
    }

    private function admit(): void
    {
        $student = $this->attempt(fn (): Student => app(AdmitStudent::class)->handle($this->admission('review')));

        if ($student instanceof Student) {
            $this->finishSave(__('people.students.added', ['name' => $student->fullName()]), 'people.students.show', ['student' => $student]);
        }
    }

    /** What the form holds, up to and including $upTo (a step). */
    private function admission(string $upTo): Admission
    {
        $reached = fn (string $step): bool => array_search($step, self::STEPS, true) <= array_search($upTo, self::STEPS, true);
        $sections = array_values(array_filter(['student', 'previous', 'address', 'office'], $reached));

        return new Admission(
            student: $this->studentData($sections),
            guardians: $reached('parents') ? $this->guardianSlots() : null,
            primary: $this->primarySlot(),
            confirmed: $this->confirmedGuardians,
            emergencyContacts: $reached('emergency') ? $this->contactRows() : null,
            enrolment: $reached('office'),
            section: $reached('office') ? $this->chosenSection() : null,
            joinedOn: $this->joinedOn,
            answers: $reached('questionnaire') ? QuestionnaireView::payload($this->questionnaire, $this->health, $this->visibleParts(), blanks: false) : null,
            answerDetails: $reached('questionnaire') ? QuestionnaireView::detailsPayload($this->questionnaireDetails, blanks: false) : [],
        );
    }

    /** The section picked, if it is one the form offers. */
    private function chosenSection(): ?Section
    {
        return $this->chosen ??= Str::isUuid($this->section) ? self::offeredSections()->whereKey($this->section)->first() : null;
    }

    /**
     * Sections a new student can join (owner decision O24): not void, in a year that is not closed: the current
     * year, an upcoming one (admission season before the year starts), or one that has begun but is not switched
     * to current yet. A closed year's are not offered (EnrolStudent refuses them too). The date joined must fall
     * within the section's year (EnrolStudent's rule, on joined_on).
     *
     * @return Builder<Section>
     */
    private static function offeredSections(): Builder
    {
        return Section::query()
            ->where('status', SectionStatus::Active)
            ->whereHas('academicYear', fn (Builder $year) => $year->open());
    }

    /** @return array<string, string> section id => "2026 · V · A": the current year's first, then by year, in the classes' order */
    private static function sectionOptions(): array
    {
        // The current year's first, then by year (a stable sort over the classes' order).
        return self::offeredSections()->with(['academicYear', 'schoolClass'])->inClassOrder()->get()
            ->sortBy(fn (Section $section): string => ($section->academicYear?->status === AcademicYearStatus::Current ? '0' : '1').$section->academicYear?->starts_on->toDateString())
            ->mapWithKeys(fn (Section $section): array => [$section->id => $section->label(withYear: true)])
            ->all();
    }

    /**
     * Everything the form holds, to read before saving: the record, and the section and date joined.
     *
     * @param  array<string, string>  $sections  sectionOptions(), as this render has them
     * @return array<string, list<array{label: string, value: string}>>
     */
    private function reviewSummary(array $sections): array
    {
        $summary = $this->summary(true);
        $summary['office'] = [
            ['label' => (string) __('people.students.field.section'), 'value' => $sections[$this->section] ?? ''],
            ['label' => (string) __('people.students.field.joined_on'), 'value' => $this->joinedOn],
            ...$summary['office'],
        ];
        $summary['questionnaire'] = QuestionnaireView::rows(
            QuestionnaireView::view($this->answerParts(), $this->questionnaire, $this->healthOpen ? 'open' : null, $this->health, editable: false),
            QuestionnaireView::detailsView($this->questionnaireDetails, editable: false),
        );

        return $summary;
    }
}
