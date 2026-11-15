<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Queries\StudentFeeSummary;
use App\Modules\Fees\Support\FeeEnrolmentView;
use App\Modules\People\Models\Student;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/fees/students/{student}`: one student's fees (design 7.1), linked from People's student page (manifest
 * `studentLinks`). For now the read side of each enrolment (Queries\StudentFeeSummary): its billing period, what was
 * agreed, the plan history and the student's own heads, or the defaults while it has no fee enrolment (none is made
 * to show it). C5b adds the charges, C7a the payments, C12 the balance and the statement. fees.status.view.
 */
#[Layout('ui::layouts.school')]
class StudentFees extends Component
{
    use RequiresPermission;

    #[Locked]
    public string $recordId = '';

    public function mount(Student $student): void
    {
        $this->requirePermission(FeesPermission::STATUS_VIEW);
        $this->recordId = $student->id;
    }

    public function render(): View
    {
        $student = Student::query()->whereKey($this->recordId)->firstOrFail();
        $school = app(CurrentSchool::class)->require();

        $enrolments = [];
        foreach (StudentFeeSummary::forStudent($student) as $row) {
            $enrolment = $row['enrolment'];
            $enrolments[] = [
                'id' => $enrolment->id,
                'year' => $enrolment->academicYear->name,
                'class' => $enrolment->schoolClass->name ?? '',
                'status' => (string) __('people.students.enrolment_status.'.$enrolment->status->value),
            ] + self::fees($row['fees']);
        }

        return view('fees::livewire.student-fees', [
            'name' => $student->fullName(),
            'student' => $student,
            'enrolments' => $enrolments,
            'studentUrl' => $this->may('people.student.view') ? route('people.students.show', ['school' => $school, 'student' => $student]) : null,
        ])->title($student->fullName());
    }

    /**
     * @return array{setUp: bool, onDefaults: bool, period: string, kind: string, plans: list<array{from: string, plan: string}>, heads: list<array{head: string, from: string, to: string}>}
     */
    private static function fees(FeeEnrolmentView $fees): array
    {
        $month = fn (CarbonImmutable $day): string => $day->translatedFormat('F Y');

        return [
            'setUp' => $fees->feeEnrolmentId !== null,
            'onDefaults' => $fees->onDefaults,
            'period' => $fees->billingFrom === null || $fees->billingTo === null ? '' : (string) __('fees.setup.months_range', ['from' => $month($fees->billingFrom), 'to' => $month($fees->billingTo)]),
            'kind' => $fees->kind === null ? '' : (string) __('fees.period_kind.'.$fees->kind->value),
            'plans' => array_map(fn (array $row): array => ['from' => $month($row['from']), 'plan' => (string) __('fees.plan.'.$row['plan']->value)], $fees->plans),
            'heads' => array_map(fn (array $row): array => ['head' => $row['head'], 'from' => $month($row['from']), 'to' => $row['to'] === null ? '' : $month($row['to'])], $fees->heads),
        ];
    }
}
