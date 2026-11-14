<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Actions\AdmitStudent;
use App\Modules\People\Actions\SaveEmergencyContacts;
use App\Modules\People\Actions\SaveQuestionnaire;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Actions\SaveStudentGuardians;
use App\Modules\People\Admission;
use App\Modules\People\Authorization\HealthAccess;
use App\Modules\People\GuardianReuseToConfirm;
use App\Modules\People\Models\Student;
use App\Modules\People\NestedFieldError;
use App\Modules\People\Questionnaires\Definition;
use App\Modules\People\Questionnaires\Sensitivity;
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
 * section is not here (ChangeSection's own screen).
 *
 * The questionnaire (QuestionnaireParts): step 7 may be skipped; its answers are checked on Next and saved at the
 * end with the rest. On the add form the health part is open at once for those who see every student's (nothing
 * stored is read). On the edit tab it starts closed: openHealth() reads it through HealthAccess (one audited read
 * per open) into $health, which is held only while the part is open and dropped on close, on leaving the tab and
 * by the save's redirect. The state goes to the browser with the page, and only an editor who may see the
 * student's health ever holds it.
 *
 * Owner decision O8: a guardian whose contacts or CID the school already has is linked only after the user agrees
 * it is the same person (GuardianReuseToConfirm); only this school's guardians are ever matched. Nothing here says
 * whether the student or a guardian has a login.
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, QuestionnaireParts, RequiresPermission, StudentRecordFields;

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

    /** The section the student joins (add form), of the current or an upcoming year: a section id among sectionOptions(); any other is refused. */
    public string $section = '';

    public string $joinedOn = '';

    /** @var array<string, string> slot => the school's existing guardian the user agreed to link there (O8) */
    #[Locked]
    public array $confirmedGuardians = [];

    /** @var array{slot: string, guardianId: string, name: string}|null the O8 question that is open */
    #[Locked]
    public ?array $reuseQuestion = null;

    /** @var array<string, array<string, string|list<string>>> the partnership and profile answers the user may see */
    public array $questionnaire = [];

    /** @var array<string, array<string, string|list<string>>> the health answers, only while that part is open */
    public array $health = [];

    /** @var array<string, string> the response's own fields (completedOn, acknowledgedBy, acknowledgedOn) */
    public array $questionnaireDetails = [];

    /** Whether the health part is open (and $health holds it): set only by mount (add form) and openHealth(). */
    #[Locked]
    public bool $healthOpen = false;

    public function mount(?Student $student = null): void
    {
        $this->requirePermission('people.student.manage');

        if ($student?->exists) {
            $this->recordId = $student->id;
            $this->fillRecord($student);
            $this->tab = in_array($this->tab, self::TABS, true) ? $this->tab : 'student';
            $response = self::storedResponse($student->id);
            $this->questionnaire = self::answerState($this->answerParts(), $response === null ? [] : $response->answers);
            $this->questionnaireDetails = self::detailState($response);

            return;
        }

        $this->blankRecord();
        $this->questionnaire = self::answerState($this->answerParts());
        $this->questionnaireDetails = self::detailState(null);
        $this->healthOpen = self::mayHealth(null);
        $this->health = $this->healthOpen ? self::answerState([Sensitivity::Health]) : [];
        $this->joinedOn = app(SchoolClock::class)->today()->toDateString();
    }

    /**
     * Every update, before its action: answers of a part the user may no longer see leave the state, so they are
     * not sent back to the browser (health dropped and closed, partnership sections removed). Stored answers stay:
     * a save sends only the sections the state still holds.
     */
    public function hydrate(): void
    {
        if ($this->healthOpen && ! self::mayHealth($this->recordId === null ? null : Student::query()->whereKey($this->recordId)->firstOrFail())) {
            $this->health = [];
            $this->healthOpen = false;
        }

        $this->questionnaire = self::onlyParts($this->questionnaire, $this->answerParts());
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

    /** A section chosen whose year does not hold the joining date moves the date into that year (today, kept within it). */
    public function updatedSection(): void
    {
        $year = $this->chosenSection()?->academicYear;

        if ($year === null) {
            return;
        }

        $start = $year->starts_on->toDateString();
        $end = $year->ends_on->toDateString();

        if ($this->joinedOn < $start || $this->joinedOn > $end) {
            $this->joinedOn = min(max(app(SchoolClock::class)->today()->toDateString(), $start), $end);
        }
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

    /** Edit tab: opens the health part, reading it through HealthAccess (refused unless it may be seen; audited). */
    public function openHealth(): void
    {
        $this->requirePermission('people.student.manage');

        if ($this->recordId === null || $this->healthOpen) {
            return;
        }

        $student = Student::query()->whereKey($this->recordId)->firstOrFail();
        abort_unless(self::mayHealth($student), 403);

        $this->health = self::answerState([Sensitivity::Health], app(HealthAccess::class)->read($student)[Definition::current()->key()] ?? []);
        $this->healthOpen = true;
    }

    /** Edit tab: closes the health part and drops its answers from the state. */
    public function closeHealth(): void
    {
        if ($this->recordId !== null) {
            $this->health = [];
            $this->healthOpen = false;
        }
    }

    /** Leaving the questionnaire tab closes the health part. */
    public function updatedTab(): void
    {
        if ($this->tab !== 'questionnaire') {
            $this->closeHealth();
        }
    }

    /** One more emergency contact row (up to SaveEmergencyContacts::MAX). */
    public function addEmergencyContact(): void
    {
        if (count($this->emergencyContacts) < SaveEmergencyContacts::MAX) {
            $this->emergencyContacts[] = ['name' => '', 'relationship' => '', 'phone' => ''];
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

        $changed = true;
        $saved = $this->attempt(function () use ($student, $tab, &$changed): bool {
            match ($tab) {
                'parents' => app(SaveStudentGuardians::class)->handle($student, $this->guardianSlots(), $this->primarySlot(), $this->confirmedGuardians),
                'emergency' => app(SaveEmergencyContacts::class)->handle($student, $this->contactRows()),
                'questionnaire' => $changed = $this->saveQuestionnaire($student),
                default => $this->saveStudentFields($student, $tab),
            };

            return true;
        });

        if ($saved === true) {
            $this->confirmedGuardians = [];
            $this->finishSave(
                $changed ? __('people.students.saved', ['name' => $student->first_name.' '.$student->last_name]) : __('people.students.questionnaire_unchanged'),
                'people.students.edit',
                ['student' => $student, 'tab' => $tab],
            );
        }
    }

    /**
     * The questionnaire tab: the parts the user may see (health only while open, and only if still allowed), blank
     * answers removing stored ones. Whether anything was written (a response started or changed).
     */
    private function saveQuestionnaire(Student $student): bool
    {
        $parts = $this->answerParts();
        if ($this->healthOpen) {
            abort_unless(self::mayHealth($student), 403);
            $parts[] = Sensitivity::Health;
        }

        $response = app(SaveQuestionnaire::class)->handle(
            $student,
            Definition::current()->key(),
            self::answersPayload($this->questionnaire, $this->health, $parts, blanks: true),
            self::detailsPayload($this->questionnaireDetails, blanks: true),
        );

        return $response->wasRecentlyCreated || $response->wasChanged();
    }

    /** How the health part shows: open, closed with its open button (edit tab), or not at all. */
    private function healthState(): ?string
    {
        if ($this->healthOpen) {
            return 'open';
        }

        return $this->recordId !== null && self::mayHealth(Student::query()->whereKey($this->recordId)->firstOrFail()) ? 'closed' : null;
    }

    /**
     * The add form's questionnaire parts: those the user may see, health while it is open and still allowed.
     *
     * @return list<Sensitivity>
     */
    private function admissionParts(): array
    {
        $parts = $this->answerParts();
        if ($this->healthOpen && self::mayHealth(null)) {
            $parts[] = Sensitivity::Health;
        }

        return $parts;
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
        }, '', [...self::FIELDS, ...self::detailFieldNames(), ...self::questionnaireFieldNames()]);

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
            answers: $reached('questionnaire') ? self::answersPayload($this->questionnaire, $this->health, $this->admissionParts(), blanks: false) : null,
            answerDetails: $reached('questionnaire') ? self::detailsPayload($this->questionnaireDetails, blanks: false) : [],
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
            'questionnaire', 'health', 'questionnaireDetails' => 'questionnaire',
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
     * Sections a new student can join (owner decision O24): not void, in the school's current year or in an upcoming
     * one (not closed, starting after today: admission season before the year starts). A past or closed year's are
     * not offered. The date joined must fall within the section's year (EnrolStudent's rule, on joined_on).
     *
     * @return Builder<Section>
     */
    private static function offeredSections(): Builder
    {
        $today = app(SchoolClock::class)->today()->toDateString();

        return Section::query()
            ->where('status', SectionStatus::Active)
            ->whereHas('academicYear', fn (Builder $year) => $year->where(fn (Builder $open) => $open
                ->where('status', AcademicYearStatus::Current)
                ->orWhere(fn (Builder $upcoming) => $upcoming->where('status', '!=', AcademicYearStatus::Closed)->where('starts_on', '>', $today))));
    }

    /** @return array<string, string> section id => "2026 · V · A": the current year's first, then by year, in the classes' order */
    private static function sectionOptions(): array
    {
        $options = [];
        $sections = self::offeredSections()->with(['academicYear', 'schoolClass'])->get()
            ->sortBy(fn (Section $section): string => sprintf(
                '%d|%s|%08d|%s|%s',
                $section->academicYear?->status === AcademicYearStatus::Current ? 0 : 1,
                $section->academicYear?->starts_on->toDateString(),
                $section->schoolClass->position ?? 0,
                $section->schoolClass->name ?? '',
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
            ...$summary['office'],
        ];
        $summary['questionnaire'] = self::questionnaireRows(
            self::questionnaireView($this->answerParts(), $this->questionnaire, $this->healthOpen ? 'open' : null, $this->health, editable: false),
            self::detailsView($this->questionnaireDetails, editable: false),
        );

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
            'questionnaireParts' => $current === 'questionnaire'
                ? self::questionnaireView($this->answerParts(), $this->questionnaire, $this->healthState(), $this->health, editable: true)
                : [],
            'detailFields' => $current === 'questionnaire' ? self::detailsView($this->questionnaireDetails, editable: true) : [],
            'backUrl' => $this->recordId === null
                ? route('people.students', ['school' => $school])
                : route('people.students.show', ['school' => $school, 'student' => $this->recordId]),
        ])->title($title);
    }
}
