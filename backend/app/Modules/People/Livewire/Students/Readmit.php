<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Actions\ReadmitStudent;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Modules\People\Support\SectionOptions;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/students/{student}/readmit`: re-admits a student who left (ReadmitStudent, owner decision O14; permission
 * people.student.readmit, the school admin's alone, checked on mount and save as the route does). A section of the
 * current year, only the class of the student's enrolment that year when the leaving closed it (read by
 * ReadmitStudent::reopenedClass(), as the Action reads it; a class change is ChangeClass's, once the student is
 * back), and the return day (the school's today by default). ReadmitStudent's refusals show under their fields; one
 * about the student (they have not left) above the form, where the page also says so.
 */
#[Layout('ui::layouts.school')]
class Readmit extends Component
{
    use HandlesFieldErrors, OnStudentRecord, RequiresPermission;

    /** The Action's fields this screen calls otherwise. */
    private const array FIELDS = ['section_id' => 'section', 'on' => 'returnOn'];

    public string $section = '';

    /** The first day back (not `$on`: that name is Livewire's own `$wire.on()` in the browser). */
    public string $returnOn = '';

    public function mount(Student $student): void
    {
        $this->requirePermission('people.student.readmit');
        $this->forStudent($student);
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

            try {
                return app(ReadmitStudent::class)->handle($student, $section, CarbonImmutable::parse($on));
            } catch (FieldError $e) {
                throw $this->aboutComingYear($e);
            }
        }, fields: self::FIELDS);

        if ($enrolment !== null) {
            $this->finishOnStudent(__('people.readmit.saved', ['name' => $student->fullName()]));
        }
    }

    /**
     * A refusal to void a coming-year enrolment (the gate's, on `enrolment`; VoidEnrolment's own, on `enrolment_id`)
     * is about an enrolment this form does not show: it is said again naming that year and what to do, with the
     * refusal's own words, above the form. Any other refusal is returned as it is.
     */
    private function aboutComingYear(FieldError $refusal): FieldError
    {
        $year = AcademicYear::current();
        if (! in_array($refusal->field, ['enrolment', 'enrolment_id'], true) || $year === null) {
            return $refusal;
        }

        $years = ReadmitStudent::closedAheadOf($this->recordId, $year)->with('academicYear')->get()
            ->map(fn (Enrolment $enrolment): string => $enrolment->academicYear->name)->unique()->sort()->implode(', ');

        return new FieldError('coming_year', 'people.readmit.coming_year_kept', ['years' => $years, 'reason' => $refusal->message()]);
    }

    public function render(): View
    {
        $student = $this->student();
        $name = $student->fullName();
        $year = AcademicYear::current();
        $closedClass = $year === null ? null : ReadmitStudent::reopenedClass($this->recordId, $year);

        return view('people::livewire.student-readmit', [
            'name' => $name,
            'hasLeft' => $student->status === StudentStatus::Left,
            'sections' => $year === null ? [] : SectionOptions::of($year->id, $closedClass),
            'ownClass' => $closedClass !== null,
            'backUrl' => $this->studentUrl(),
        ])->title(__('people.readmit.title_for', ['name' => $name]));
    }
}
