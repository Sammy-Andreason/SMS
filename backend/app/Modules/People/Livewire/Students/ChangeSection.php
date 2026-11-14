<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Actions\ChangeSection as ChangeSectionAction;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\People\Support\ChangeableEnrolment;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/students/{student}/change-section`: moves the student to another section of the same year and class from a
 * date (ChangeSection: the current placement ends the day before, a new one starts that day; the enrolment is not
 * touched). The enrolment changed is the student's active one with an open placement, the current year's when
 * there is one (ChangeableEnrolment); a student with none gets a note, and a save is refused under the section.
 * An enrolment in a closed year is changed by a school admin only (O18): anyone else is refused the screen.
 */
#[Layout('ui::layouts.school')]
class ChangeSection extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** The Action's fields this screen calls otherwise. */
    private const array FIELDS = ['section_id' => 'section', 'on' => 'changeOn'];

    #[Locked]
    public string $studentId = '';

    /** The enrolment whose section changes ('' when the student has none to change). */
    #[Locked]
    public string $enrolmentId = '';

    public string $section = '';

    /** The first day in the new section (not `$on`: that name is Livewire's own `$wire.on()` in the browser). */
    public string $changeOn = '';

    /** This request's student row (not state: private). */
    private ?Student $student = null;

    /** This request's enrolment, with its year, class and placements (not state: private). */
    private ?Enrolment $enrolment = null;

    public function mount(Student $student): void
    {
        $this->requirePermission('people.student.manage');
        $this->studentId = $student->id;
        $enrolment = ChangeableEnrolment::of($student->id);
        // A closed year's sections are the school admin's alone (O18); the Action refuses the save too.
        abort_if($enrolment !== null && ! app(ChangeSectionAction::class)->mayChangeIn($enrolment), 403);
        $this->enrolmentId = $enrolment->id ?? '';
        $this->changeOn = app(SchoolClock::class)->today()->toDateString();
    }

    public function save(): void
    {
        $this->requirePermission('people.student.manage');

        $changed = $this->handleFieldErrors(function (): EnrolmentPlacement {
            $enrolment = $this->enrolment();
            if ($enrolment === null) {
                throw new FieldError('section_id', 'people.enrolment.not_placed');
            }

            $to = Str::isUuid($this->section) ? Section::query()->whereKey($this->section)->first() : null;
            if ($to === null) {
                throw new FieldError('section_id', 'people.change_section.section_required');
            }

            $on = FieldInput::date($this->changeOn, new FieldError('on', 'people.change_section.date_invalid'))
                ?? throw new FieldError('on', 'people.change_section.date_invalid');

            return app(ChangeSectionAction::class)->handle($enrolment, $to, CarbonImmutable::parse($on));
        }, fields: self::FIELDS);

        if ($changed !== null) {
            $student = $this->student();
            $this->finishSave(
                __('people.change_section.saved', ['name' => $student->fullName()]),
                'people.students.show',
                ['student' => $student, 'tab' => 'office'],
            );
        }
    }

    public function render(): View
    {
        $student = $this->student();
        $enrolment = $this->enrolment();
        $name = $student->fullName();
        $school = app(CurrentSchool::class)->require();

        $history = [];
        $sections = [];
        if ($enrolment !== null) {
            $prefix = ($enrolment->academicYear->name).' · '.($enrolment->schoolClass->name ?? '');
            $history = $enrolment->placements->sortBy(fn (EnrolmentPlacement $p): string => $p->starts_on->toDateString())
                ->map(fn (EnrolmentPlacement $placement): array => [
                    'section' => $prefix.' · '.($placement->section->name ?? ''),
                    'from' => $placement->starts_on->toDateString(),
                    'to' => $placement->ends_on?->toDateString(),
                ])
                ->values()
                ->all();

            $current = $enrolment->placements->firstWhere('ends_on', null)?->section_id;
            $sections = Section::query()
                ->where('academic_year_id', $enrolment->academic_year_id)
                ->where('class_id', $enrolment->class_id)
                ->where('status', SectionStatus::Active)
                ->when($current !== null, fn (Builder $query) => $query->whereKeyNot($current))
                ->inClassOrder()
                ->get()
                ->mapWithKeys(fn (Section $section): array => [$section->id => $prefix.' · '.$section->name])
                ->all();
        }

        return view('people::livewire.student-change-section', [
            'name' => $name,
            'history' => $history,
            'sections' => $sections,
            'backUrl' => route('people.students.show', ['school' => $school, 'student' => $student, 'tab' => 'office']),
        ])->title(__('people.change_section.title_for', ['name' => $name]));
    }

    private function student(): Student
    {
        return $this->student ??= Student::query()->whereKey($this->studentId)->firstOrFail();
    }

    private function enrolment(): ?Enrolment
    {
        return $this->enrolment ??= $this->enrolmentId === '' ? null
            : Enrolment::query()->with(['academicYear', 'schoolClass', 'placements.section'])->whereKey($this->enrolmentId)->first();
    }
}
