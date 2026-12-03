<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Modules\People\Support\YearsToEnrol;
use App\Modules\School\Models\AcademicYear;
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
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/students/{student}/enrol?year=`: enrols an existing student in a year (EnrolStudent; O24): the current year or an
 * upcoming one (YearsToEnrol; the first in which the student has no enrolment that is not void, unless `year` names
 * another), a section of that year that is not void, of any class (a student held back joins the same class again, one
 * who skipped promotion is placed by hand), labelled "class · section" in the classes' order, and the joining day (the
 * school's today kept within the year, set again when the year changes). EnrolStudent's refusals show under their
 * fields; one about the student (they have left) above the form, where the page also says so.
 */
#[Layout('ui::layouts.school')]
class Enrol extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** The Action's fields this screen calls otherwise. */
    private const array FIELDS = ['section_id' => 'section', 'joined_on' => 'joinedOn'];

    #[Locked]
    public string $recordId = '';

    /** The year's id: one of YearsToEnrol::all() (URL state, checked). */
    #[Url]
    public string $year = '';

    public string $section = '';

    /** The first day in the section. */
    public string $joinedOn = '';

    /** This request's student row (not state: private). */
    private ?Student $student = null;

    public function mount(Student $student): void
    {
        $this->requirePermission('people.student.manage');
        $this->recordId = $student->id;
        $this->student = $student;
        $this->pickYear($this->year === '' ? null : $this->year);
    }

    public function updatedYear(): void
    {
        $this->pickYear($this->year);
    }

    public function save(): void
    {
        $this->requirePermission('people.student.manage');

        $student = $this->student();
        $enrolled = $this->handleFieldErrors(function () use ($student): Enrolment {
            $section = (Str::isUuid($this->section) ? Section::query()->whereKey($this->section)->first() : null)
                ?? throw new FieldError('section_id', 'people.enrol.section_required');
            $on = FieldInput::requiredDate($this->joinedOn, new FieldError('joined_on', 'people.enrol.date_invalid'));

            return app(EnrolStudent::class)->handle($student, $section, CarbonImmutable::parse($on));
        }, fields: self::FIELDS);

        if ($enrolled !== null) {
            $this->finishSave(__('people.enrol.saved', ['name' => $student->fullName()]), 'people.students.show', ['student' => $student, 'tab' => 'office']);
        }
    }

    public function render(): View
    {
        $student = $this->student();
        $name = $student->fullName();
        $years = YearsToEnrol::all()->mapWithKeys(fn (AcademicYear $year): array => [$year->id => $year->name.' · '.__('school.setup.years.status.'.$year->status->value)])->all();

        return view('people::livewire.student-enrol', [
            'name' => $name,
            'hasLeft' => $student->status === StudentStatus::Left,
            'years' => $years,
            'sections' => self::sectionsOf($this->year),
            'backUrl' => route('people.students.show', ['school' => app(CurrentSchool::class)->require(), 'student' => $student, 'tab' => 'office']),
        ])->title(__('people.enrol.title_for', ['name' => $name]));
    }

    /**
     * Chooses the year $id when it is one to enrol in, else the first in which the student has no enrolment (else the
     * first of all); the section is chosen again, and the day is the school's today kept within the year.
     */
    private function pickYear(?string $id): void
    {
        $years = YearsToEnrol::all();
        $year = $years->firstWhere('id', $id) ?? YearsToEnrol::free($this->recordId)->first() ?? $years->first();

        $this->year = $year->id ?? '';
        $this->section = '';
        $this->joinedOn = $year === null ? '' : $year->clamp(app(SchoolClock::class)->today()->toDateString());
    }

    /** @return array<string, string> the year's sections that are not void, id => "V · A", in the classes' order */
    private static function sectionsOf(string $yearId): array
    {
        if (! Str::isUuid($yearId)) {
            return [];
        }

        return Section::query()->where('academic_year_id', $yearId)->where('status', SectionStatus::Active)->with('schoolClass')->inClassOrder()->get()
            ->mapWithKeys(fn (Section $section): array => [$section->id => $section->label()])
            ->all();
    }

    private function student(): Student
    {
        return $this->student ??= Student::query()->whereKey($this->recordId)->firstOrFail();
    }
}
