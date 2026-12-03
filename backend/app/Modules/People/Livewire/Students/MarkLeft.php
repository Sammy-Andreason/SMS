<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Modules\People\UpcomingEnrolmentChoice;
use App\Modules\School\AcademicYearStatus;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\AsksToConfirm;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/students/{student}/leave`: marks an active student as left (SaveStudent with status left, owner decision O7): the
 * leaving day (the school's today by default) and, only when the student has an active enrolment in a year that has
 * not started, whether to close or void it (O13). A confirm step names the student, their class this year and the
 * day; SaveStudent's refusals then show under their fields, a refusal to void the coming-year enrolment (VoidEnrolment,
 * or the gate a module binds, Fees' while money hangs on it) under the choice. A student who has already left gets a
 * note and nothing to save: SaveStudent would write nothing for them.
 */
#[Layout('ui::layouts.school')]
class MarkLeft extends Component
{
    use AsksToConfirm, HandlesFieldErrors, RequiresPermission;

    /** The refusals of the coming-year void (VoidEnrolment's, and the gate's) belong to the choice. */
    private const array FIELDS = ['enrolment' => 'upcomingEnrolment', 'enrolment_id' => 'upcomingEnrolment'];

    #[Locked]
    public string $recordId = '';

    /** The leaving day (not `$on`: that name is Livewire's own `$wire.on()` in the browser). */
    public string $leftOn = '';

    /** close|void (UpcomingEnrolmentChoice), asked only when there is a coming-year enrolment. */
    public string $upcomingEnrolment = '';

    /** This request's student row (not state: private). */
    private ?Student $student = null;

    public function mount(Student $student): void
    {
        $this->requirePermission('people.student.manage');
        $this->recordId = $student->id;
        $this->student = $student;
        $this->leftOn = app(SchoolClock::class)->today()->toDateString();
    }

    /** Opens the confirm step (the form's submit). */
    public function askLeave(): void
    {
        $this->requirePermission('people.student.manage');

        if ($this->student()->status === StudentStatus::Active) {
            $this->ask('leave');
        }
    }

    /** The confirm step's Mark as left. */
    public function save(): void
    {
        $this->requirePermission('people.student.manage');

        if ($this->asked('leave') === null) {
            return;
        }

        // A copy of its own: SaveStudent fills the model it is given before a refusal can roll the save back, and
        // this request's page must still show the student as stored.
        $student = Student::query()->whereKey($this->recordId)->firstOrFail();
        $saved = $this->handleFieldErrors(fn (): Student => app(SaveStudent::class)->handle([
            'status' => StudentStatus::Left->value,
            'left_on' => $this->leftOn,
            'upcoming_enrolment' => $this->upcomingEnrolment,
        ], $student), fields: self::FIELDS);
        // A refusal shows under its field, on the form behind the dialog.
        $this->closeKeepingErrors();

        if ($saved !== null) {
            $this->finishSave(__('people.leave.saved', ['name' => $student->fullName()]), 'people.students.show', ['student' => $student, 'tab' => 'office']);
        }
    }

    public function render(): View
    {
        $student = $this->student();
        $name = $student->fullName();
        $class = $this->currentEnrolment()?->schoolClass?->name;
        $day = $this->leftOn === '' ? app(SchoolClock::class)->today()->toDateString() : $this->leftOn;

        return view('people::livewire.student-leave', [
            'name' => $name,
            'hasLeft' => $student->status === StudentStatus::Left,
            'upcoming' => $this->upcomingYears(),
            'choices' => [
                UpcomingEnrolmentChoice::Close->value => __('people.leave.choice.close'),
                UpcomingEnrolmentChoice::Void->value => __('people.leave.choice.void'),
            ],
            'confirm' => $class === null
                ? __('people.leave.confirm_no_class', ['name' => $name, 'day' => $day])
                : __('people.leave.confirm', ['name' => $name, 'class' => $class, 'day' => $day]),
            'backUrl' => route('people.students.show', ['school' => app(CurrentSchool::class)->require(), 'student' => $student, 'tab' => 'office']),
        ])->title(__('people.leave.title_for', ['name' => $name]));
    }

    private function student(): Student
    {
        return $this->student ??= Student::query()->whereKey($this->recordId)->firstOrFail();
    }

    /** The student's active enrolment in the current year, with its class: the one the leaving closes. */
    private function currentEnrolment(): ?Enrolment
    {
        return Enrolment::query()->with('schoolClass')->where('student_id', $this->recordId)->where('status', EnrolmentStatus::Active)
            ->whereHas('academicYear', fn (Builder $year) => $year->where('status', AcademicYearStatus::Current))->first();
    }

    /**
     * The names of the years that have not started in which the student has an active enrolment (O13's question).
     *
     * @return list<string>
     */
    private function upcomingYears(): array
    {
        return array_values(Enrolment::query()->with('academicYear')->where('student_id', $this->recordId)->where('status', EnrolmentStatus::Active)
            ->whereHas('academicYear', fn (Builder $year) => $year->where('status', AcademicYearStatus::Upcoming))->get()
            ->sortBy(fn (Enrolment $enrolment): string => $enrolment->academicYear->starts_on->toDateString())
            ->map(fn (Enrolment $enrolment): string => $enrolment->academicYear->name)->all());
    }
}
