<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Actions\ChangeSection;
use App\Modules\People\Authorization\HealthAccess;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\People\Questionnaires\Definition;
use App\Modules\People\Questionnaires\QuestionnaireView;
use App\Modules\People\StudentStatus;
use App\Modules\People\Support\ChangeableEnrolment;
use App\Modules\People\Support\YearsToEnrol;
use App\Platform\Authorization\AccessContext;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\StudentLinks;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/students/{student}`: the student's record to read, in the form's sections as tabs, for anyone who may view
 * students (principal and facilitator read; a manager also gets Edit). The CID and passport number show only to
 * those who may edit the student; the allergy badge to every viewer (O25).
 *
 * The header also links the pages other modules keep about the student (manifest `studentLinks`, Ui\StudentLinks:
 * Fees' student fees page), each for a module switched on here and a viewer who holds its permission; People names
 * no module.
 *
 * The year-end screens (Task 23) are offered where their Action would not refuse on the student's status: Mark as
 * left and Enrol in a year to a manager for an active student (Enrol only while a current or upcoming year has no
 * enrolment of theirs that is not void, YearsToEnrol), Re-admit to one who may re-admit (the school admin, O14) for a
 * student who has left. A student who has left shows the day they left (leavingDay()).
 *
 * The Parents tab shows the current parents and, to those who may manage students, the past parents (links ended by
 * UnlinkGuardian, Task 22): who, in which slot, the day each was removed (the school's date) and the reason.
 *
 * The Questionnaire tab (QuestionnaireParts) shows the parts the viewer may see. No answer is component state: each
 * render reads the partnership and profile answers it shows. The health part starts closed; openHealth() reads it
 * through HealthAccess (refused unless allowed, audited once) for that one render, and is never kept, so the next
 * update shows the part closed again and nothing is re-read without asking.
 *
 * @phpstan-import-type PartView from QuestionnaireView
 * @phpstan-import-type DetailView from QuestionnaireView
 */
#[Layout('ui::layouts.school')]
class Show extends Component
{
    use QuestionnaireParts, RequiresPermission, StudentRecordFields;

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

    /** This request's student row (not state: private). */
    private ?Student $loaded = null;

    /** This request's answer to mayHealth() (not state: private). */
    private ?bool $healthAllowed = null;

    public function mount(Student $student): void
    {
        $this->requirePermission('people.student.view');
        $this->recordId = $student->id;
        $this->loaded = $student;
        // The state goes to the browser with the page: identity numbers only to those who may edit the student.
        $this->fillRecord($student, identityNumbers: $this->may('people.student.manage'));
    }

    /** Opens the health part for this render: refused unless HealthAccess allows; the read is audited. */
    public function openHealth(): void
    {
        $this->requirePermission('people.student.view');

        abort_unless($this->mayHealthHere(), 403);

        $this->shownHealth = app(HealthAccess::class)->read($this->record())[Definition::current()->key()] ?? [];
    }

    /** Closes the health part (it holds nothing to drop: the next render shows it closed). */
    public function closeHealth(): void
    {
        $this->shownHealth = null;
    }

    /**
     * The questionnaire tab: the parts the viewer may see, to read, and the response's own fields.
     *
     * @return array{parts: list<PartView>, details: list<DetailView>}
     */
    private function questionnaireTab(): array
    {
        $response = self::storedResponse($this->recordId);
        $health = match (true) {
            $this->shownHealth !== null => 'open',
            $this->mayHealthHere() => 'closed',
            default => null,
        };

        return [
            'parts' => QuestionnaireView::view($this->answerParts(), $response === null ? [] : $response->answers, $health, $this->shownHealth ?? [], editable: false),
            'details' => QuestionnaireView::detailsView(QuestionnaireView::detailState($response), editable: false),
        ];
    }

    /**
     * The student's enrolments that are not void, newest year first, with their year, class and placements.
     *
     * @return Collection<int, Enrolment>
     */
    private function enrolments(): Collection
    {
        return Enrolment::query()->where('student_id', $this->recordId)->where('status', '!=', EnrolmentStatus::Void)
            ->with(['academicYear', 'schoolClass', 'placements.section'])->get()
            ->sortByDesc(fn (Enrolment $enrolment): string => $enrolment->academicYear->starts_on->toDateString())
            ->values();
    }

    /**
     * The enrolments as rows: year, class, section (today's placement, or the last) and status.
     *
     * @param  Collection<int, Enrolment>  $enrolments
     * @return list<array{year: string, class: string, section: string, status: string}>
     */
    private static function enrolmentRows(Collection $enrolments): array
    {
        $today = app(SchoolClock::class)->today()->toDateString();
        $rows = [];

        foreach ($enrolments as $enrolment) {
            $placements = $enrolment->placements->sortBy(fn (EnrolmentPlacement $placement): string => $placement->starts_on->toDateString());
            $placement = $placements->first(fn (EnrolmentPlacement $p): bool => $p->covers($today)) ?? $placements->last();

            $rows[] = [
                'year' => $enrolment->academicYear->name,
                'class' => $enrolment->schoolClass->name ?? '',
                'section' => $placement?->section->name ?? '',
                'status' => (string) __('people.students.enrolment_status.'.$enrolment->status->value),
            ];
        }

        return $rows;
    }

    /**
     * The student's ended guardian links, the latest first: name, slot, the school's day it ended, and why.
     *
     * @return list<array{name: string, slot: string, on: string, reason: string}>
     */
    private function pastParents(): array
    {
        $clock = app(SchoolClock::class);
        $rows = [];
        foreach (GuardianStudent::query()->ended()->with('guardian')->where('student_id', $this->recordId)->orderByDesc('ended_at')->orderByDesc('id')->get() as $link) {
            $rows[] = [
                'name' => $link->guardian->name ?? '',
                'slot' => $link->role?->label() ?? '',
                'on' => $link->ended_at === null ? '' : $clock->local($link->ended_at)->toDateString(),
                'reason' => $link->end_reason ?? '',
            ];
        }

        return $rows;
    }

    /**
     * The day a student who has left left: the latest leaving day among their enrolments closed by a leaving. One
     * closed before its year started (Enrolment::closedAhead(), O13's close, the enrolments ReadmitStudent voids on a
     * return) is not a day they left, so it does not count; nor, then, does a real leaving on a year's very first day
     * (an accepted edge: the record shows no day). Null when no enrolment was closed (a leaver never enrolled).
     */
    private static function leavingDay(string $studentId): ?string
    {
        $day = Enrolment::query()->where('student_id', $studentId)->where('status', EnrolmentStatus::Left)
            ->whereNotIn('id', Enrolment::query()->where('student_id', $studentId)->closedAhead()->select('id'))
            ->max('left_on');

        return is_string($day) ? CarbonImmutable::parse(substr($day, 0, 10))->translatedFormat(Column::DATE_FORMAT) : null;
    }

    private function record(): Student
    {
        return $this->loaded ??= Student::query()->whereKey($this->recordId)->firstOrFail();
    }

    private function mayHealthHere(): bool
    {
        return $this->healthAllowed ??= self::mayHealth($this->record());
    }

    public function render(): View
    {
        $student = $this->record();
        $tab = in_array($this->tab, self::TABS, true) ? $this->tab : 'student';
        $enrolments = $tab === 'office' ? $this->enrolments() : null;
        $managers = $this->may('people.student.manage');
        $active = $student->status === StudentStatus::Active;
        $name = $student->fullName();
        $school = app(CurrentSchool::class)->require();

        return view('people::livewire.student-show', [
            'name' => $name,
            'student' => $student,
            'current' => $tab,
            'sectionLabels' => self::sectionLabels(),
            'statusLabel' => (string) __($active ? 'people.students.status.active' : 'people.students.status.left'),
            'tabs' => self::TABS,
            'summary' => [$tab => $this->summary($managers, only: $tab)[$tab] ?? []],
            'enrolments' => $enrolments === null ? [] : self::enrolmentRows($enrolments),
            'pastParents' => $tab === 'parents' && $managers ? $this->pastParents() : [],
            'questionnaire' => $tab === 'questionnaire' ? $this->questionnaireTab() : null,
            'allergy' => $student->hasAllergyNote(),
            'editUrl' => $managers ? route('people.students.edit', ['school' => $school, 'student' => $student, 'tab' => $tab]) : null,
            // The year-end screens, each only where its Action would not refuse on the student's status (Task 23).
            'leaveUrl' => $managers && $active ? route('people.students.leave', ['school' => $school, 'student' => $student]) : null,
            'enrolUrl' => $managers && $active && YearsToEnrol::hasFree($student->id) ? route('people.students.enrol', ['school' => $school, 'student' => $student]) : null,
            'readmitUrl' => ! $active && $this->may('people.student.readmit') ? route('people.students.readmit', ['school' => $school, 'student' => $student]) : null,
            'leftOn' => $active ? null : self::leavingDay($student->id),
            // A leaving day recorded in advance: still here until then, and the leave screen changes or cancels it.
            'leavingOn' => $active ? $student->leavingOn()?->translatedFormat(Column::DATE_FORMAT) : null,
            // A section change for a manager, when the student is in a section they may change (a closed year's: O18).
            'changeSectionUrl' => $managers && $enrolments !== null && ($changeable = ChangeableEnrolment::among($enrolments)) !== null && app(ChangeSection::class)->mayChangeIn($changeable)
                ? route('people.students.change-section', ['school' => $school, 'student' => $student]) : null,
            'backUrl' => route('people.students', ['school' => $school]),
            'moduleLinks' => ($access = AccessContext::current()) === null ? [] : app(StudentLinks::class)->for($access, $school, $student->id),
        ])->title($name);
    }
}
