<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Actions\SaveEmergencyContacts;
use App\Modules\People\Actions\SaveQuestionnaire;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Actions\SaveStudentGuardians;
use App\Modules\People\Authorization\HealthAccess;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\People\NestedFieldError;
use App\Modules\People\Questionnaires\Definition;
use App\Modules\People\Questionnaires\QuestionnaireView;
use App\Modules\People\Questionnaires\Sensitivity;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/students/{student}/edit`: the add form's sections as tabs, saved by their Actions: the student's own tabs
 * together (SaveStudent), parents, emergency contacts and the questionnaire each on their own. A save stays on the
 * page, so what is typed on another tab is kept until saved there. Changing the class or section is not here
 * (ChangeSection's own screen).
 *
 * The questionnaire tab's answers are read into the state when the tab is first opened. Its health part starts
 * closed: openHealth() reads it through HealthAccess (one audited read per open) into $health, which is held only
 * while the part is open and dropped on close, on leaving the tab and by the questionnaire's save. The state goes to
 * the browser with the page, and only an editor who may see the student's health ever holds it (StudentForm has
 * the rest).
 */
#[Layout('ui::layouts.school')]
class Edit extends Component
{
    use RequiresPermission, StudentForm;

    #[Locked]
    public string $recordId = '';

    /** The tab (URL state, checked against TABS). */
    #[Url]
    public string $tab = 'student';

    /** Whether the questionnaire's stored answers are in the state yet (read when its tab is first opened). */
    #[Locked]
    public bool $questionnaireLoaded = false;

    /** This request's student row (not state: private). */
    private ?Student $loaded = null;

    public function mount(Student $student): void
    {
        $this->requirePermission('people.student.manage');

        $this->recordId = $student->id;
        $this->loaded = $student;
        $this->fillRecord($student);
        $this->tab = in_array($this->tab, self::TABS, true) ? $this->tab : 'student';

        if ($this->tab === 'questionnaire') {
            $this->loadQuestionnaire();
        }
    }

    /** Saves the open tab. */
    public function save(): void
    {
        $this->requirePermission('people.student.manage');
        $this->saveTab();
    }

    /** O8: yes, the same person; then saves the tab again. */
    public function confirmReuse(): void
    {
        $this->requirePermission('people.student.manage');

        if ($this->reuseQuestion === null) {
            return;
        }

        $this->confirmedGuardians[$this->reuseQuestion['slot']] = $this->reuseQuestion['guardianId'];
        $this->reuseQuestion = null;
        $this->saveTab();
    }

    /** Opens the health part, reading it through HealthAccess (refused unless it may be seen; audited). */
    public function openHealth(): void
    {
        $this->requirePermission('people.student.manage');

        if ($this->healthOpen) {
            return;
        }

        abort_unless($this->mayHealthHere(), 403);

        $this->health = QuestionnaireView::state([Sensitivity::Health], app(HealthAccess::class)->read($this->record())[Definition::current()->key()] ?? []);
        $this->healthOpen = true;
    }

    /** Closes the health part and drops its answers from the state. */
    public function closeHealth(): void
    {
        $this->health = [];
        $this->healthOpen = false;
    }

    /** Opening the questionnaire tab reads its answers (once); leaving it closes the health part. */
    public function updatedTab(): void
    {
        if ($this->tab === 'questionnaire') {
            $this->loadQuestionnaire();

            return;
        }

        $this->closeHealth();
    }

    public function render(): View
    {
        $current = $this->currentSection();
        $name = trim(((string) ($this->details['firstName'] ?? '')).' '.((string) ($this->details['lastName'] ?? '')));
        $school = app(CurrentSchool::class)->require();

        return $this->formView(__('people.students.edit', ['name' => $name]), route('people.students.show', ['school' => $school, 'student' => $this->recordId]), [
            'questionnaireParts' => $current === 'questionnaire'
                ? QuestionnaireView::view($this->answerParts(), $this->questionnaire, $this->healthState(), $this->health, editable: true)
                : [],
        ]);
    }

    protected function currentSection(): string
    {
        return in_array($this->tab, self::TABS, true) ? $this->tab : 'student';
    }

    protected function openSection(string $section): void
    {
        $this->tab = $section;
    }

    protected function mayHealthHere(): bool
    {
        return $this->healthAllowed ??= self::mayHealth($this->record());
    }

    /** The student, read once per request. */
    private function record(): Student
    {
        return $this->loaded ??= Student::query()->whereKey($this->recordId)->firstOrFail();
    }

    /** The questionnaire's stored answers (those the user may see) and its own fields into the state, once. */
    private function loadQuestionnaire(): void
    {
        if ($this->questionnaireLoaded) {
            return;
        }

        $response = self::storedResponse($this->recordId);
        $this->questionnaire = QuestionnaireView::state($this->answerParts(), $response === null ? [] : $response->answers);
        $this->questionnaireDetails = QuestionnaireView::detailState($response);
        $this->questionnaireLoaded = true;
    }

    /**
     * Saves the open tab, and the form stays: the other tabs keep what was typed in them. The student's own tabs
     * (STUDENT_FIELDS' sections) are one SaveStudent call, whichever of them is open, so an edit on one is never
     * dropped by a save from another. The saved part is read back (as stored: a phone normalised, a text trimmed).
     */
    private function saveTab(): void
    {
        $student = $this->record();
        $tab = $this->currentSection();

        $changed = $this->attempt(function () use ($student, $tab): bool {
            if ($tab === 'questionnaire') {
                $changed = $this->saveQuestionnaire($student);
                $this->closeHealth();

                return $changed;
            }

            if ($tab === 'parents') {
                $this->saveParents($student);
                $this->fillGuardians($student);
            } elseif ($tab === 'emergency') {
                app(SaveEmergencyContacts::class)->handle($student, $this->contactRows());
                $this->fillContacts($student);
            } else {
                $this->loaded = NestedFieldError::within('student', fn (): Student => app(SaveStudent::class)->handle($this->studentData(array_keys(self::STUDENT_FIELDS)), $student));
                $this->fillDetails($this->loaded);
            }

            return true;
        });

        if ($changed !== null) {
            $this->confirmedGuardians = [];
            $this->showSaved($changed ? __('people.students.saved', ['name' => $this->record()->fullName()]) : __('people.students.questionnaire_unchanged'));
        }
    }

    /**
     * The parents tab. There is no unlinking yet: a stored parent's slot left blank is refused on that slot, rather
     * than skipped and reported saved.
     */
    private function saveParents(Student $student): void
    {
        $slots = $this->guardianSlots();

        foreach (GuardianStudent::query()->where('student_id', $student->id)->whereNotNull('role')->get(['role']) as $link) {
            $slot = $link->role?->value;

            if ($slot !== null && ! isset($slots[$slot])) {
                throw new FieldError('guardians.'.$slot.'.name', 'people.students.parent_cannot_remove');
            }
        }

        app(SaveStudentGuardians::class)->handle($student, $slots, $this->primarySlot($slots), $this->confirmedGuardians);
    }

    /**
     * The questionnaire tab: the parts the user may see (health only while open, and only if still allowed), blank
     * answers removing stored ones. Whether anything was written (a response started or changed).
     */
    private function saveQuestionnaire(Student $student): bool
    {
        // Never saved from a state not read yet: its blanks would remove the stored answers.
        $this->loadQuestionnaire();
        abort_unless(! $this->healthOpen || $this->mayHealthHere(), 403);

        $response = app(SaveQuestionnaire::class)->handle(
            $student,
            Definition::current()->key(),
            QuestionnaireView::payload($this->questionnaire, $this->health, $this->visibleParts(), blanks: true),
            QuestionnaireView::detailsPayload($this->questionnaireDetails, blanks: true),
        );

        return $response->wasRecentlyCreated || $response->wasChanged();
    }

    /** How the health part shows: open, closed with its open button, or not at all. */
    private function healthState(): ?string
    {
        if ($this->healthOpen) {
            return 'open';
        }

        return $this->mayHealthHere() ? 'closed' : null;
    }
}
