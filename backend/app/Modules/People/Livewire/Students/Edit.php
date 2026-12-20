<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Actions\ChangeJoiningDay;
use App\Modules\People\Actions\SaveEmergencyContacts;
use App\Modules\People\Actions\SaveQuestionnaire;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Actions\SaveStudentGuardians;
use App\Modules\People\Actions\UnlinkGuardian;
use App\Modules\People\Authorization\HealthAccess;
use App\Modules\People\GuardianChangeToConfirm;
use App\Modules\People\GuardianRole;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\People\NestedFieldError;
use App\Modules\People\Questionnaires\Definition;
use App\Modules\People\Questionnaires\QuestionnaireView;
use App\Modules\People\Questionnaires\Sensitivity;
use App\Modules\People\SlotChange;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\AsksToConfirm;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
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
 *
 * Parents (Task 22): each filled slot, and each parent linked before the slots existed (listed apart), has
 * "Remove from this student" (UnlinkGuardian, behind a confirm with a
 * reason, which warns when the parent is the primary or the last one and says which other children keep them). A
 * blanked slot is refused, never taken as a removal. Typing another name, phone, email or CID over a filled slot asks
 * whether it is a correction to the same person (saved on the guardian their other children share) or a different
 * person (the one in the slot removed with a reason and the new one linked, in one transaction): the answers are
 * $slotChanges, kept until the tab saves.
 */
#[Layout('ui::layouts.school')]
class Edit extends Component
{
    use AsksToConfirm, RequiresPermission, StudentForm;

    #[Locked]
    public string $recordId = '';

    /** The tab (URL state, checked against TABS). */
    #[Url]
    public string $tab = 'student';

    /** Whether the questionnaire's stored answers are in the state yet (read when its tab is first opened). */
    #[Locked]
    public bool $questionnaireLoaded = false;

    /** @var array{slot: string, linkId: string, name: string}|null the open question about a filled slot typed over */
    #[Locked]
    public ?array $changeQuestion = null;

    /** @var array<string, array{linkId: string, reason: string|null}> slot => the answer given (reason: a different person) */
    #[Locked]
    public array $slotChanges = [];

    /**
     * The day the student joined this year's class, as typed (the Office tab; full test walk 1 M5). Empty, and not
     * shown, while the student has no enrolment in the current year.
     */
    public string $joinedOn = '';

    /**
     * The joining day as stored when the form last read it: the Office tab changes the day only when what is typed
     * differs from this, so a save of another field never writes a day back over a correction made meanwhile
     * (full test fix review M2).
     */
    #[Locked]
    public string $joinedOnStored = '';

    /** Whether the student had an enrolment in the current year when the form opened ($joinedOn is its day). */
    #[Locked]
    public bool $joinedOnEditable = false;

    /** This request's student row (not state: private). */
    private ?Student $loaded = null;

    public function mount(Student $student): void
    {
        $this->requirePermission('people.student.manage');

        $this->recordId = $student->id;
        $this->loaded = $student;
        $this->fillRecord($student);
        $current = $student->currentEnrolment;
        $this->joinedOnEditable = $current !== null;
        $this->joinedOn = $this->joinedOnStored = $current?->joined_on->toDateString() ?? '';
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

    /** Opens the confirm to take the parent in $slot off this student; nothing when the slot holds nobody. */
    public function askRemove(string $slot): void
    {
        $this->requirePermission('people.student.manage');

        $role = GuardianRole::tryFrom($slot);
        $id = $role === null ? null : GuardianStudent::query()->current()->where('student_id', $this->recordId)->where('role', $role)->value('id');
        if (is_string($id)) {
            $this->ask('remove', $id);
        }
    }

    /** The same for a parent linked before the slots existed (no slot), named by the link; nothing for any other link. */
    public function askRemoveUnslotted(string $linkId): void
    {
        $this->requirePermission('people.student.manage');

        if (! Str::isUuid($linkId)) {
            return;
        }

        $id = GuardianStudent::query()->current()->where('student_id', $this->recordId)->whereNull('role')->whereKey($linkId)->value('id');
        if (is_string($id)) {
            $this->ask('remove', $id);
        }
    }

    /** The confirm's yes: the parent is taken off this student, with the reason typed (UnlinkGuardian). */
    public function removeParent(): void
    {
        $this->requirePermission('people.student.manage');

        $id = $this->asked('remove');
        if ($id === null || $id === '') {
            return;
        }

        $link = GuardianStudent::query()->with('guardian')->where('student_id', $this->recordId)->whereKey($id)->first();
        $removed = $this->handleFieldErrors(fn (): GuardianStudent => $link === null ? throw new FieldError('link', 'people.guardian.link_not_found') : app(UnlinkGuardian::class)->handle($link, $this->reason));

        if ($removed === null) {
            if ($this->refusedField !== 'reason') {
                $this->closeKeepingErrors();
            }

            return;
        }

        // Only the removed slot is cleared: what is typed in the others stays, as a tab switch keeps it.
        $this->stopAsking();
        $slot = $link?->role?->value;
        if ($slot !== null) {
            $this->guardians[$slot] = array_map(fn (): string => '', $this->guardians[$slot]);
            $this->primaryGuardian = $this->primaryGuardian === $slot ? '' : $this->primaryGuardian;
            unset($this->slotChanges[$slot]);
        }
        $this->showSaved(__('people.students.removed', ['name' => $link?->guardian->name ?? '', 'student' => $this->record()->fullName()]));
    }

    /** The answer to the open question about a slot typed over: the same person, corrected; then saves the tab again. */
    public function confirmCorrection(): void
    {
        $this->requirePermission('people.student.manage');

        if ($this->changeQuestion === null) {
            return;
        }

        $this->slotChanges[$this->changeQuestion['slot']] = ['linkId' => $this->changeQuestion['linkId'], 'reason' => null];
        $this->changeQuestion = null;
        $this->saveTab();
    }

    /** The other answer: a different person, who replaces the one in the slot (removed with the reason typed). */
    public function confirmDifferent(): void
    {
        $this->requirePermission('people.student.manage');

        if ($this->changeQuestion === null) {
            return;
        }

        $reason = $this->handleFieldErrors(fn (): string => FieldInput::requiredText($this->reason, new FieldError('reason', 'people.guardian.end_reason_required')));
        if ($reason === null) {
            return;
        }

        $this->slotChanges[$this->changeQuestion['slot']] = ['linkId' => $this->changeQuestion['linkId'], 'reason' => $reason];
        $this->changeQuestion = null;
        $this->reason = '';
        $this->saveTab();
    }

    /**
     * A slot's fields edited: an answer given about that slot (correction or different person) was about what was
     * typed then, so it is dropped and the next save asks again.
     */
    public function updatedGuardians(mixed $value, string $key): void
    {
        unset($this->slotChanges[explode('.', $key)[0]]);
    }

    /** Closes the question about a slot typed over; nothing is saved. */
    public function cancelChange(): void
    {
        $this->changeQuestion = null;
        $this->reason = '';
        $this->resetErrorBag();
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
            'removable' => $current === 'parents' ? $this->filledSlots() : [],
            'unslotted' => $current === 'parents' ? $this->unslottedParents() : [],
            'removal' => $this->removal(),
            'changing' => $this->changeQuestion,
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
    /**
     * The Office tab's joining day, when the student has an enrolment this year: ChangeJoiningDay, only when the day
     * typed is not the one the form read ($joinedOnStored); then the form shows the day as stored now.
     */
    private function saveJoiningDay(): void
    {
        $enrolment = $this->joinedOnEditable ? $this->record()->currentEnrolment : null;
        if ($enrolment === null) {
            return;
        }

        if ($this->joinedOn !== $this->joinedOnStored) {
            NestedFieldError::within('enrolment', function () use ($enrolment): void {
                $day = FieldInput::requiredDate($this->joinedOn, new FieldError('joined_on', 'people.admission.joined_on_invalid'), new FieldError('joined_on', 'people.admission.joined_on_required'));
                app(ChangeJoiningDay::class)->handle($enrolment, CarbonImmutable::parse($day));
            });
        }
        $this->joinedOn = $this->joinedOnStored = $enrolment->refresh()->joined_on->toDateString();
    }

    private function saveTab(): void
    {
        $student = $this->record();
        $tab = $this->currentSection();

        $changed = $this->attempt(function () use ($student, $tab): bool|string|null {
            if ($tab === 'questionnaire') {
                $changed = $this->saveQuestionnaire($student);
                $this->closeHealth();

                return $changed;
            }

            if ($tab === 'parents') {
                try {
                    $this->saveParents($student);
                } catch (GuardianChangeToConfirm $e) {
                    $this->changeQuestion = ['slot' => $e->role->value, 'linkId' => $e->linkId, 'name' => $e->guardianName];
                    $this->reason = '';

                    return null;
                }
                $this->fillGuardians($student);
                $corrected = array_filter($this->slotChanges, fn (array $change): bool => $change['reason'] === null) !== [];

                return $corrected ? 'corrected' : true;
            } elseif ($tab === 'emergency') {
                app(SaveEmergencyContacts::class)->handle($student, $this->contactRows());
                $this->fillContacts($student);
            } else {
                // One transaction: a refused joining day saves nothing of the tab, and the other way round.
                $this->loaded = Transactions::run(function () use ($student, $tab): Student {
                    if ($tab === 'office') {
                        $this->saveJoiningDay();
                    }

                    return NestedFieldError::within('student', fn (): Student => app(SaveStudent::class)->handle($this->studentData(array_keys(self::STUDENT_FIELDS)), $student));
                });
                $this->fillDetails($this->loaded);
            }

            return true;
        });

        if ($changed !== null) {
            $this->confirmedGuardians = [];
            $this->slotChanges = [];
            $this->showSaved(match ($changed) {
                'corrected' => __('people.students.saved_correction', ['name' => $this->record()->fullName()]),
                false => __('people.students.questionnaire_unchanged'),
                default => __('people.students.saved', ['name' => $this->record()->fullName()]),
            });
        }
    }

    /**
     * The parents tab, in SaveStudentGuardians' one transaction: the slots typed are the whole set (a stored parent's
     * slot left blank is refused on that slot, read under the student's lock), with the answers about slots typed
     * over ($slotChanges).
     */
    private function saveParents(Student $student): void
    {
        $slots = $this->guardianSlots();
        $changes = [];
        foreach ($this->slotChanges as $slot => $change) {
            $changes[$slot] = $change['reason'] === null ? SlotChange::correction($change['linkId']) : SlotChange::replacement($change['linkId'], $change['reason']);
        }

        app(SaveStudentGuardians::class)->handle($student, $slots, $this->primarySlot($slots), $this->confirmedGuardians, changes: $changes, whole: true);
    }

    /**
     * The slots that hold a parent now (each offers Remove).
     *
     * @return list<string>
     */
    private function filledSlots(): array
    {
        $slots = [];
        foreach (GuardianStudent::query()->current()->where('student_id', $this->recordId)->whereNotNull('role')->get(['role']) as $link) {
            if ($link->role !== null) {
                $slots[] = $link->role->value;
            }
        }

        return $slots;
    }

    /**
     * The parents linked before the slots existed (no slot): not in the slots, but parents all the same, so listed
     * to be removed.
     *
     * @return list<array{id: string, name: string}>
     */
    private function unslottedParents(): array
    {
        $rows = [];
        foreach (GuardianStudent::query()->current()->with('guardian')->where('student_id', $this->recordId)->whereNull('role')->orderBy('id')->get() as $link) {
            $rows[] = ['id' => $link->id, 'name' => $link->guardian->name ?? ''];
        }

        return $rows;
    }

    /**
     * What the open removal confirm says: who, and whether they are the primary or the last parent, and the other
     * children of the school who keep them.
     *
     * @return array{name: string, student: string, others: string, primary: bool, last: bool}|null
     */
    private function removal(): ?array
    {
        $id = $this->asked('remove');
        $link = $id === null || $id === '' ? null : GuardianStudent::query()->current()->with('guardian')->where('student_id', $this->recordId)->whereKey($id)->first();
        if ($link === null || $link->guardian === null) {
            return null;
        }

        $others = $link->guardian->students()->whereKeyNot($this->recordId)->orderBy('first_name')->orderBy('last_name')->get()
            ->map(fn (Student $child): string => $child->fullName())->implode(', ');

        return [
            'name' => $link->guardian->name,
            'student' => $this->record()->fullName(),
            'others' => $others,
            'primary' => $link->is_primary,
            'last' => ! GuardianStudent::query()->current()->where('student_id', $this->recordId)->whereKeyNot($link->id)->exists(),
        ];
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
