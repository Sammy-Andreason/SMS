<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Authorization\HealthAccess;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/students/{student}`: the student's record to read, in the form's sections as tabs, for anyone who may view
 * students (principal and facilitator read; a manager also gets Edit). The CID and passport number show only to
 * those who may edit the student; the allergy badge only where HealthAccess allows (owner decision O21). The
 * questionnaire's tab is Task 14.2's. Nothing here says whether the student or a guardian has a login.
 */
#[Layout('ui::layouts.school')]
class Show extends Component
{
    use RequiresPermission, StudentRecordFields;

    public const array TABS = ['student', 'previous', 'parents', 'address', 'emergency', 'office'];

    #[Locked]
    public string $recordId = '';

    #[Url]
    public string $tab = 'student';

    public function mount(Student $student): void
    {
        $this->requirePermission('people.student.view');
        $this->recordId = $student->id;
        $this->fillRecord($student);

        // The state goes to the browser with the page: identity numbers only to those who may edit the student.
        if (! $this->may('people.student.manage')) {
            $this->forgetIdentityNumbers();
        }
    }

    /**
     * The student's enrolments, newest year first: year, class, section (today's placement, or the last) and status.
     *
     * @return list<array{year: string, class: string, section: string, status: string}>
     */
    private function enrolments(): array
    {
        $today = app(SchoolClock::class)->today()->toDateString();
        $rows = [];

        $enrolments = Enrolment::query()->where('student_id', $this->recordId)->where('status', '!=', EnrolmentStatus::Void)
            ->with(['academicYear', 'schoolClass', 'placements.section'])->get()
            ->sortByDesc(fn (Enrolment $enrolment): string => $enrolment->academicYear->starts_on->toDateString());

        foreach ($enrolments as $enrolment) {
            $placements = $enrolment->placements->sortBy(fn ($placement): string => $placement->starts_on->toDateString());
            $placement = $placements->first(fn ($p): bool => $p->starts_on->toDateString() <= $today && ($p->ends_on === null || $p->ends_on->toDateString() >= $today))
                ?? $placements->last();

            $rows[] = [
                'year' => $enrolment->academicYear->name,
                'class' => $enrolment->schoolClass->name ?? '',
                'section' => $placement?->section->name ?? '',
                'status' => (string) __('people.students.enrolment_status.'.$enrolment->status->value),
            ];
        }

        return $rows;
    }

    public function render(): View
    {
        $student = Student::query()->whereKey($this->recordId)->firstOrFail();
        $tab = in_array($this->tab, self::TABS, true) ? $this->tab : 'student';
        $managers = $this->may('people.student.manage');
        $name = $student->first_name.' '.$student->last_name;
        $school = app(CurrentSchool::class)->require();

        return view('people::livewire.student-show', [
            'name' => $name,
            'student' => $student,
            'current' => $tab,
            'sectionLabels' => self::sectionLabels(),
            'statusLabel' => (string) __($student->status === StudentStatus::Active ? 'people.students.status.active' : 'people.students.status.left'),
            'tabs' => self::TABS,
            'summary' => [$tab => $this->summary($managers)[$tab] ?? []],
            'enrolments' => $tab === 'office' ? $this->enrolments() : [],
            'allergy' => $student->hasAllergyNote() && app(HealthAccess::class)->canView($student),
            'editUrl' => $managers ? route('people.students.edit', ['school' => $school, 'student' => $student, 'tab' => $tab]) : null,
            'backUrl' => route('people.students', ['school' => $school]),
        ])->title($name);
    }
}
