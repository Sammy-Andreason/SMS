<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Actions\SaveEmergencyContacts;
use App\Modules\People\Dzongkhag;
use App\Modules\People\Gender;
use App\Modules\People\GuardianReuseToConfirm;
use App\Modules\People\GuardianRole;
use App\Modules\People\Questionnaires\QuestionnaireView;
use App\Modules\People\Questionnaires\Sensitivity;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;

/**
 * What the add form (Create) and the edit form (Edit) share, over one view (`student-form`): the record's state
 * (StudentRecordFields), the questionnaire's (QuestionnaireParts), owner decision O8's question about a reused
 * guardian, and how a refusal opens the step or tab of its field.
 *
 * O8: a guardian whose contacts or CID the school already has is linked only after the user agrees it is the same
 * person (GuardianReuseToConfirm); only this school's guardians are ever matched.
 *
 * The health part's answers are held in $health only while the part is open, and only by an editor who may see
 * them: every update drops them first if that is no longer so (hydrate()).
 */
trait StudentForm
{
    use HandlesFieldErrors, QuestionnaireParts, StudentRecordFields;

    /** Fields of the Actions this form names otherwise. */
    private const array FIELDS = ['enrolment.section_id' => 'section', 'enrolment.joined_on' => 'joinedOn'];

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

    /** This request's answer to mayHealthHere() (not state: private). */
    private ?bool $healthAllowed = null;

    /** The step or tab open. */
    abstract protected function currentSection(): string;

    /** Opens the step or tab of a refused field. */
    abstract protected function openSection(string $section): void;

    /** Whether the user may see this form's student's health part (asked once per request). */
    abstract protected function mayHealthHere(): bool;

    /**
     * Every update, before its action: answers of a part the user may no longer see leave the state, so they are
     * not sent back to the browser (health dropped and closed, partnership sections removed). Stored answers stay:
     * a save sends only the sections the state still holds.
     */
    public function hydrate(): void
    {
        if ($this->healthOpen && ! $this->mayHealthHere()) {
            $this->health = [];
            $this->healthOpen = false;
        }

        $this->questionnaire = QuestionnaireView::onlyParts($this->questionnaire, $this->answerParts());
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

    /**
     * The questionnaire parts the user may see: the answer parts, and health while it is open and still allowed.
     *
     * @return list<Sensitivity>
     */
    private function visibleParts(): array
    {
        $parts = $this->answerParts();
        if ($this->healthOpen && $this->mayHealthHere()) {
            $parts[] = Sensitivity::Health;
        }

        return $parts;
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
        }, '', fn (): array => [...self::FIELDS, ...self::detailFieldNames(), ...QuestionnaireView::fieldNames()]);

        if ($this->reuseQuestion !== null) {
            $this->openSection('parents');
        }

        if ($this->refusedField !== null) {
            $this->openSection($this->sectionOf($this->refusedField));
        }

        return $result;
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
            default => $this->currentSection(),
        };
    }

    /**
     * The form's view, with what both forms show; $data is the form's own.
     *
     * @param  array<string, mixed>  $data
     */
    private function formView(string $title, string $backUrl, array $data): View
    {
        $current = $this->currentSection();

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
            'steps' => Create::STEPS,
            'tabs' => self::TABS,
            'genders' => $this->optionsOf(Gender::class),
            'dzongkhags' => $this->optionsOf(Dzongkhag::class),
            'slotLabels' => $this->optionsOf(GuardianRole::class),
            'sections' => [],
            'summary' => [],
            'maxContacts' => SaveEmergencyContacts::MAX,
            'questionnaireParts' => [],
            'detailFields' => $current === 'questionnaire' ? QuestionnaireView::detailsView($this->questionnaireDetails, editable: true) : [],
            'backUrl' => $backUrl,
            // The edit form's parents: the slots offering Remove, the removal confirm and the typed-over question.
            'removable' => [],
            'unslotted' => [],
            'removal' => null,
            'changing' => null,
            ...$data,
        ])->title($title);
    }
}
