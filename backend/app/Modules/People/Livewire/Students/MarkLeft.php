<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Modules\People\UpcomingEnrolmentChoice;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\AsksToConfirm;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\Options;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/students/{student}/leave`: marks an active student as left (SaveStudent with status left, owner decision O7): the
 * leaving day (the school's today by default) and, only when the student has an active enrolment in a year that has
 * not started (Enrolment::activeInUpcomingYear(), the set SaveStudent asks about), whether to close or void it (O13).
 * A confirm step names the student, their class this year and the day, and warns when the day has not come yet; a day that is not a date is refused under the
 * field before it opens. SaveStudent's refusals then show under their fields, a refusal to void the coming-year
 * enrolment (VoidEnrolment, or the gate a module binds, Fees' while money hangs on it) under the choice. A student who
 * has already left gets a note and nothing to save: SaveStudent would write nothing for them.
 */
#[Layout('ui::layouts.school')]
class MarkLeft extends Component
{
    use AsksToConfirm, HandlesFieldErrors, OnStudentRecord, RequiresPermission;

    /** The refusals of the coming-year void (VoidEnrolment's, and the gate's) belong to the choice. */
    private const array FIELDS = ['enrolment' => 'upcomingEnrolment', 'enrolment_id' => 'upcomingEnrolment'];

    /** The leaving day (not `$on`: that name is Livewire's own `$wire.on()` in the browser). */
    public string $leftOn = '';

    /** close|void (UpcomingEnrolmentChoice), asked only when there is a coming-year enrolment. */
    public string $upcomingEnrolment = '';

    public function mount(Student $student): void
    {
        $this->requirePermission('people.student.manage');
        $this->forStudent($student);
        $this->leftOn = app(SchoolClock::class)->today()->toDateString();
    }

    /** Opens the confirm step (the form's submit), once the day reads as a date (SaveStudent's own parse). */
    public function askLeave(): void
    {
        $this->requirePermission('people.student.manage');

        $readable = $this->attempt(fn (): ?string => FieldInput::date($this->leftOn, new FieldError('left_on', 'people.student.left_on_invalid')));

        if ($readable && $this->student()->status === StudentStatus::Active) {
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

        $student = $this->student();
        $saved = $this->handleFieldErrors(fn (): Student => app(SaveStudent::class)->handle([
            'status' => StudentStatus::Left->value,
            'left_on' => $this->leftOn,
            'upcoming_enrolment' => $this->upcomingEnrolment,
        ], $student), fields: self::FIELDS);
        // A refusal shows under its field, on the form behind the dialog.
        $this->closeKeepingErrors();

        if ($saved !== null) {
            $this->finishOnStudent(__('people.leave.saved', ['name' => $student->fullName()]));
        }
    }

    public function render(): View
    {
        $student = $this->student();
        $name = $student->fullName();
        $hasLeft = $student->status === StudentStatus::Left;

        return view('people::livewire.student-leave', [
            'name' => $name,
            'hasLeft' => $hasLeft,
            // Each only where the view shows it: the question on the form, the message in the open dialog.
            'upcoming' => $hasLeft ? [] : $this->upcomingYears(),
            'choices' => Options::fromEnum(UpcomingEnrolmentChoice::class, 'people.leave.choice.'),
            'confirm' => $this->asking === 'leave' ? $this->confirmMessage($name) : '',
            'warning' => $this->asking === 'leave' ? $this->warning() : '',
            'backUrl' => $this->studentUrl(),
        ])->title(__('people.leave.title_for', ['name' => $name]));
    }

    /** The confirm step's question: the student, their class this year (the enrolment the leaving closes) and the day. */
    private function confirmMessage(string $name): string
    {
        $class = $this->student()->currentEnrolment()->where('status', EnrolmentStatus::Active)->with('schoolClass')->first()?->schoolClass?->name;
        $typed = FieldInput::isDate($this->leftOn) ? CarbonImmutable::parse($this->leftOn) : app(SchoolClock::class)->today();
        $day = $typed->translatedFormat(Column::DATE_FORMAT);

        return $class === null
            ? (string) __('people.leave.confirm_no_class', ['name' => $name, 'day' => $day])
            : (string) __('people.leave.confirm', ['name' => $name, 'class' => $class, 'day' => $day]);
    }

    /**
     * The confirm step's warning. A leaving day after today is accepted (owner decision O15), so the step says what it
     * does (full test walk 1 M1, walk 2 Major 4): the student is marked as left at once, the day cannot be changed, and
     * fees run to it.
     */
    private function warning(): string
    {
        // Compared as calendar days: the school's today carries the school's time zone.
        return FieldInput::isDate($this->leftOn) && $this->leftOn > app(SchoolClock::class)->today()->toDateString()
            ? (string) __('people.leave.warning_future', ['day' => CarbonImmutable::parse($this->leftOn)->translatedFormat(Column::DATE_FORMAT)])
            : (string) __('people.leave.warning');
    }

    /**
     * The names of the years that have not started in which the student has an active enrolment (O13's question).
     *
     * @return list<string>
     */
    private function upcomingYears(): array
    {
        return array_values(Enrolment::query()->with('academicYear')->where('student_id', $this->recordId)->activeInUpcomingYear()->get()
            ->sortBy(fn (Enrolment $enrolment): string => $enrolment->academicYear->starts_on->toDateString())
            ->map(fn (Enrolment $enrolment): string => $enrolment->academicYear->name)->all());
    }
}
