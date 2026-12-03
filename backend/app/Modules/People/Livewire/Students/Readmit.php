<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Actions\ReadmitStudent;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/students/{student}/readmit`: re-admits a student who left (ReadmitStudent, owner decision O14; permission
 * people.student.readmit, the school admin's alone, checked on mount and save as the route does). A section of the
 * current year, only the class of the student's enrolment that year when the leaving closed it (a class change is
 * ChangeClass's, once the student is back), and the return day (the school's today by default). ReadmitStudent's
 * refusals show under their fields; one about the student (they have not left) above the form, where the page also
 * says so.
 */
#[Layout('ui::layouts.school')]
class Readmit extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** The Action's fields this screen calls otherwise. */
    private const array FIELDS = ['section_id' => 'section', 'on' => 'returnOn'];

    #[Locked]
    public string $recordId = '';

    public string $section = '';

    /** The first day back (not `$on`: that name is Livewire's own `$wire.on()` in the browser). */
    public string $returnOn = '';

    /** This request's student row (not state: private). */
    private ?Student $student = null;

    public function mount(Student $student): void
    {
        $this->requirePermission('people.student.readmit');
        $this->recordId = $student->id;
        $this->student = $student;
        $this->returnOn = app(SchoolClock::class)->today()->toDateString();
    }

    public function save(): void
    {
        $this->requirePermission('people.student.readmit');

        $student = $this->student();
        $enrolment = $this->handleFieldErrors(function () use ($student): Enrolment {
            $section = (Str::isUuid($this->section) ? Section::query()->whereKey($this->section)->first() : null)
                ?? throw new FieldError('section_id', 'people.readmit.section_required');
            $on = FieldInput::requiredDate($this->returnOn, new FieldError('on', 'people.readmit.date_invalid'));

            return app(ReadmitStudent::class)->handle($student, $section, CarbonImmutable::parse($on));
        }, fields: self::FIELDS);

        if ($enrolment !== null) {
            $this->finishSave(__('people.readmit.saved', ['name' => $student->fullName()]), 'people.students.show', ['student' => $student, 'tab' => 'office']);
        }
    }

    public function render(): View
    {
        $student = $this->student();
        $name = $student->fullName();
        $year = AcademicYear::current();
        $closedClass = $year === null ? null : $this->closedClassIn($year);

        return view('people::livewire.student-readmit', [
            'name' => $name,
            'hasLeft' => $student->status === StudentStatus::Left,
            'sections' => $year === null ? [] : self::sections($year, $closedClass),
            'ownClass' => $closedClass !== null,
            'backUrl' => route('people.students.show', ['school' => app(CurrentSchool::class)->require(), 'student' => $student, 'tab' => 'office']),
        ])->title(__('people.readmit.title_for', ['name' => $name]));
    }

    /** The class of the student's enrolment in $year when the leaving closed it (it reopens in that class); else null. */
    private function closedClassIn(AcademicYear $year): ?string
    {
        $classId = Enrolment::query()->where('student_id', $this->recordId)->where('academic_year_id', $year->id)
            ->where('status', EnrolmentStatus::Left)->value('class_id');

        return is_string($classId) ? $classId : null;
    }

    /** @return array<string, string> $year's sections that are not void (of $classId only, when given), id => "V · A" */
    private static function sections(AcademicYear $year, ?string $classId): array
    {
        return Section::query()->where('academic_year_id', $year->id)->where('status', SectionStatus::Active)
            ->when($classId !== null, fn (Builder $query) => $query->where('class_id', $classId))
            ->with('schoolClass')->inClassOrder()->get()
            ->mapWithKeys(fn (Section $section): array => [$section->id => $section->label()])
            ->all();
    }

    private function student(): Student
    {
        return $this->student ??= Student::query()->whereKey($this->recordId)->firstOrFail();
    }
}
