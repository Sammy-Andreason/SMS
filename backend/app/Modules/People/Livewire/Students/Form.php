<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Actions\AdmitStudent;
use App\Modules\People\Actions\SaveEmergencyContacts;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Actions\SaveStudentGuardians;
use App\Modules\People\Admission;
use App\Modules\People\GuardianReuseToConfirm;
use App\Modules\People\Models\Student;
use App\Modules\People\NestedFieldError;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/students/create`: adding a student, in the paper form's steps (PRD 6.1b): student, previous education, parents,
 * address, emergency contacts, class and office use, questionnaire, review and save. Each Next runs AdmitStudent's
 * check on what is filled in so far (the Actions' own rules, rolled back), Back keeps what was typed, and nothing
 * is saved until Review and save (AdmitStudent, one transaction). A refusal then opens the step of its field.
 *
 * `/students/{student}/edit`: the same sections as tabs, each saved on its own by its Action. Changing the class or
 * section is not here (ChangeSection's own screen), nor is the questionnaire yet (its tab, Task 14.2).
 *
 * Owner decision O8: a guardian whose contacts or CID the school already has is linked only after the user agrees
 * it is the same person (GuardianReuseToConfirm); only this school's guardians are ever matched. Nothing here says
 * whether the student or a guardian has a login.
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, RequiresPermission, StudentRecordFields;

    /** The add form's steps, in order. */
    public const array STEPS = ['student', 'previous', 'parents', 'address', 'emergency', 'office', 'questionnaire', 'review'];

    /** The edit form's tabs. */
    public const array TABS = ['student', 'previous', 'parents', 'address', 'emergency', 'office', 'questionnaire'];

    /** Fields of the Actions this form names otherwise. */
    private const array FIELDS = ['enrolment.section_id' => 'section', 'enrolment.joined_on' => 'joinedOn'];

    #[Locked]
    public ?string $recordId = null;

    /** The add form's step (an index of STEPS). Moved only by next(), back() and goToStep(). */
    #[Locked]
    public int $step = 0;

    /** The furthest step reached, so the step list may jump back to any step already checked. */
    #[Locked]
    public int $reached = 0;

    /** The edit form's tab (URL state, checked against TABS). */
    #[Url]
    public string $tab = 'student';

    /** The current year's section the student joins (add form): a section id among sectionOptions(). */
    public string $section = '';

    public string $joinedOn = '';

    /** @var array<string, string> slot => the school's existing guardian the user agreed to link there (O8) */
    #[Locked]
    public array $confirmedGuardians = [];

    /** @var array{slot: string, guardianId: string, name: string}|null the O8 question that is open */
    #[Locked]
    public ?array $reuseQuestion = null;

    public function mount(?Student $student = null): void
    {
        $this->requirePermission('people.student.manage');

        if ($student?->exists) {
            $this->recordId = $student->id;
            $this->fillRecord($student);
            $this->tab = in_array($this->tab, self::TABS, true) ? $this->tab : 'student';

            return;
        }

        $this->blankRecord();
        $this->joinedOn = app(SchoolClock::class)->today()->toDateString();
    }

    /** Checks the step against the Actions and moves on, or shows why not (or asks about a reused guardian). */
    public function next(): void
    {
        $this->requirePermission('people.student.manage');

        if ($this->recordId !== null || $this->step >= count(self::STEPS) - 1) {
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

    /** Add form: Review and save. Edit form: saves the open tab. */
    public function save(): void
    {
        $this->requirePermission('people.student.manage');

        if ($this->recordId === null) {
            $this->admit();

            return;
        }

        $this->saveTab();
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

        match (true) {
            $this->recordId !== null => $this->saveTab(),
            self::STEPS[$this->step] === 'review' => $this->admit(),
            default => $this->next(),
        };
    }

    /** O8: not the same person; the user changes the contacts instead. */
    public function cancelReuse(): void
    {
        $this->reuseQuestion = null;
    }

    /** One more emergency contact row (up to SaveEmergencyContacts::MAX). */
    public function addEmergencyContact(): void
    {
        if (count($this->emergencyContacts) < SaveEmergencyContacts::MAX) {
            $this->emergencyContacts[] = ['name' => '', 'relationship' => '', 'phone' => ''];
        }
    }

    /** A section chosen whose year does not hold the joining date moves the date into that year. */
    public function updatedSection(): void
    {
        $year = $this->chosenSection()?->academicYear;

        if ($year === null) {
            return;
        }

        $today = app(SchoolClock::class)->today()->toDateString();
        $start = $year->starts_on->toDateString();
        $end = $year->ends_on->toDateString();

        if ($this->joinedOn < $start || $this->joinedOn > $end) {
            $this->joinedOn = min(max($today, $start), $end);
        }
    }

    private function admit(): void
    {
        $student = $this->attempt(fn (): Student => app(AdmitStudent::class)->handle($this->admission('review')));

        if ($student instanceof Student) {
            $this->finishSave(__('people.students.added', ['name' => $student->first_name.' '.$student->last_name]), 'people.students.show', ['student' => $student]);
        }
    }

    private function saveTab(): void
    {
        $student = Student::query()->whereKey($this->recordId)->firstOrFail();
        $tab = in_array($this->tab, self::TABS, true) ? $this->tab : 'student';

        $saved = $this->attempt(function () use ($student, $tab): bool {
            match ($tab) {
                'parents' => app(SaveStudentGuardians::class)->handle($student, $this->guardianSlots(), $this->primarySlot(), $this->confirmedGuardians),
                'emergency' => app(SaveEmergencyContacts::class)->handle($student, $this->contactRows()),
                // Task 14.2: the questionnaire tab saves itself.
                'questionnaire' => null,
                default => $this->saveStudentFields($student, $tab),
            };

            return true;
        });

        if ($saved === true) {
            $this->confirmedGuardians = [];
            $this->finishSave(__('people.students.saved', ['name' => $student->first_name.' '.$student->last_name]), 'people.students.edit', ['student' => $student, 'tab' => $tab]);
        }
    }

    /** One tab of the student's own fields; its refusals named as the add form names them (`student.{field}`). */
    private function saveStudentFields(Student $student, string $tab): Student
    {
        try {
            return app(SaveStudent::class)->handle($this->studentData([$tab]), $student);
        } catch (FieldError $e) {
            throw NestedFieldError::in('student', $e);
        }
    }

    /**
     * Runs $action; a FieldError shows under its field (and opens its step), a reused guardian opens the O8 question.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $action
     * @return TResult|null
     */
    private function attempt(Closure $action): mixed
    {
        $this->reuseQuestion = null;

        $result = $this->handleFieldErrors(function () use ($action): mixed {
            try {
                return $action();
            } catch (GuardianReuseToConfirm $e) {
                $this->reuseQuestion = ['slot' => $e->role->value, 'guardianId' => $e->guardianId, 'name' => $e->guardianName];

                return null;
            }
        }, '', [...self::FIELDS, ...self::detailFieldNames()]);

        if ($this->reuseQuestion !== null) {
            $this->openSection('parents');
        }

        $errors = $this->getErrorBag();
        $field = $errors instanceof MessageBag ? ($errors->keys()[0] ?? null) : null;
        if (is_string($field)) {
            $this->openSection($this->sectionOf($field));
        }

        return $result;
    }

    /** What the add form holds, up to and including $upTo (a step). */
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
            section: $this->chosenSection(),
            joinedOn: $this->joinedOn,
            answers: null,
        );
    }

    /** The section of the form an error key belongs to. */
    private function sectionOf(string $field): string
    {
        $head = explode('.', $field)[0];

        if ($head === 'details') {
            $snake = Str::snake(explode('.', $field)[1] ?? '');
            foreach (self::STUDENT_FIELDS as $section => $fields) {
                if (in_array($snake, $fields, true)) {
                    return $section;
                }
            }

            return 'student';
        }

        return match ($head) {
            'guardians' => 'parents',
            'emergencyContacts' => 'emergency',
            'section', 'joinedOn' => 'office',
            'questionnaire' => 'questionnaire',
            default => $this->recordId === null ? self::STEPS[$this->step] : $this->tab,
        };
    }

    private function openSection(string $section): void
    {
        if ($this->recordId !== null) {
            $this->tab = $section;

            return;
        }

        $index = array_search($section, self::STEPS, true);
        if (is_int($index) && $index <= $this->step) {
            $this->step = $index;
        }
    }

    /** The section picked, if it is one the form offers. */
    private function chosenSection(): ?Section
    {
        return Str::isUuid($this->section) ? self::offeredSections()->whereKey($this->section)->first() : null;
    }

    /**
     * Sections a new student can join: not void, in a year that is current or still to come.
     *
     * @return Builder<Section>
     */
    private static function offeredSections(): Builder
    {
        return Section::query()
            ->where('status', SectionStatus::Active)
            ->whereHas('academicYear', fn (Builder $year) => $year->where('status', '!=', AcademicYearStatus::Closed));
    }

    /** @return array<string, string> section id => "2026 · V · A", current year first */
    private static function sectionOptions(): array
    {
        $options = [];
        $sections = self::offeredSections()->with(['academicYear', 'schoolClass'])->get()
            ->sortBy(fn (Section $section): string => sprintf(
                '%d|%s|%08d|%s',
                $section->academicYear?->status === AcademicYearStatus::Current ? 0 : 1,
                $section->academicYear?->starts_on->toDateString(),
                $section->schoolClass->position ?? 0,
                $section->name,
            ));

        foreach ($sections as $section) {
            $options[$section->id] = implode(' · ', [$section->academicYear->name ?? '', $section->schoolClass->name ?? '', $section->name]);
        }

        return $options;
    }

    /**
     * Everything the add form holds, to read before saving: the record, and the section and date joined.
     *
     * @return array<string, list<array{label: string, value: string}>>
     */
    private function reviewSummary(): array
    {
        $summary = $this->summary(true);
        $summary['office'] = [
            ['label' => (string) __('people.students.field.section'), 'value' => self::sectionOptions()[$this->section] ?? ''],
            ['label' => (string) __('people.students.field.joined_on'), 'value' => $this->joinedOn],
            ...$summary['office'] ?? [],
        ];

        return $summary;
    }

    public function render(): View
    {
        $name = trim(((string) ($this->details['firstName'] ?? '')).' '.((string) ($this->details['lastName'] ?? '')));
        $title = $this->recordId === null ? __('people.students.add') : __('people.students.edit', ['name' => $name]);
        $school = app(CurrentSchool::class)->require();
        $current = $this->recordId === null ? self::STEPS[$this->step] : $this->tab;

        return view('people::livewire.student-form', [
            'title' => $title,
            'current' => $current,
            'sectionLabels' => self::sectionLabels(),
            'intro' => (string) __(match ($current) {
                'student' => 'people.students.intro.student',
                'previous' => 'people.students.intro.previous',
                'parents' => 'people.students.intro.parents',
                'address' => 'people.students.intro.address',
                'emergency' => 'people.students.intro.emergency',
                'office' => 'people.students.intro.office',
                'questionnaire' => 'people.students.intro.questionnaire',
                default => 'people.students.intro.review',
            }),
            'steps' => self::STEPS,
            'tabs' => self::TABS,
            'genders' => self::genderOptions(),
            'dzongkhags' => self::dzongkhagOptions(),
            'slotLabels' => self::slotOptions(),
            'sections' => $this->recordId === null && in_array($current, ['office', 'review'], true) ? self::sectionOptions() : [],
            'summary' => $current === 'review' ? $this->reviewSummary() : [],
            'maxContacts' => SaveEmergencyContacts::MAX,
            'backUrl' => $this->recordId === null
                ? route('people.students', ['school' => $school])
                : route('people.students.show', ['school' => $school, 'student' => $this->recordId]),
        ])->title($title);
    }
}
