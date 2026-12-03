<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\Queries\StudentFeeSummary;
use App\Modules\Fees\Support\FeeEnrolmentView;
use App\Modules\Fees\Support\MonthLabels;
use App\Modules\People\Models\Student;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/fees/students/{student}`: one student's fees (design 7.1), linked from People's student page (manifest
 * `studentLinks`). For now the read side of each enrolment (Queries\StudentFeeSummary): its billing period, what was
 * agreed, the plan history and the student's own heads, or the defaults while it has no fee enrolment (none is made
 * to show it), and its charges with what is still owed on each (C5b); and the student's payments, each with what
 * went to charges and what is held in advance (C7a). C12 adds the balance and the statement. fees.status.view.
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

        $charges = self::charges($student);
        $enrolments = [];
        foreach (StudentFeeSummary::forStudent($student) as $row) {
            $enrolment = $row['enrolment'];
            $enrolments[] = [
                'id' => $enrolment->id,
                'year' => $enrolment->academicYear->name,
                'class' => $enrolment->schoolClass->name ?? '',
                'status' => (string) __('people.students.enrolment_status.'.$enrolment->status->value),
                'charges' => $charges[$enrolment->id]['rows'] ?? [],
                'owed' => ($charges[$enrolment->id]['owed'] ?? Money::zero())->format(),
            ] + self::fees($row['fees']);
        }

        $payments = self::payments($student);

        return view('fees::livewire.student-fees', [
            'name' => $student->fullName(),
            'student' => $student,
            'enrolments' => $enrolments,
            'payments' => $payments['rows'],
            'advance' => $payments['advance']->format(),
            'studentUrl' => $this->may('people.student.view') ? route('people.students.show', ['school' => $school, 'student' => $student]) : null,
        ])->title($student->fullName());
    }

    /**
     * The student's charges by enrolment, in the order issued, each with what is still owed on it (Queries\Outstanding),
     * and each enrolment's total still owed.
     *
     * @return array<string, array{rows: list<array{description: string, issued: string, due: string, amount: string, owed: string}>, owed: Money}>
     */
    private static function charges(Student $student): array
    {
        $charges = FeeCharge::query()->where('student_id', $student->id)->orderBy('issued_on')->orderBy('id')->get();
        $owed = Outstanding::of($charges);
        $byEnrolment = [];
        foreach ($charges as $charge) {
            $outstanding = $owed[$charge->id] ?? Money::zero();
            $byEnrolment[$charge->enrolment_id]['rows'][] = [
                'description' => $charge->description,
                'issued' => $charge->issued_on->translatedFormat(Column::DATE_FORMAT),
                'due' => $charge->due_on->translatedFormat(Column::DATE_FORMAT),
                'amount' => $charge->amount->format(),
                'owed' => $outstanding->format(),
            ];
            $byEnrolment[$charge->enrolment_id]['owed'] = ($byEnrolment[$charge->enrolment_id]['owed'] ?? Money::zero())->plus($outstanding);
        }

        return $byEnrolment;
    }

    /**
     * The student's part of each payment, newest first: the receipt, the bank's date, the method and reference, what
     * the student's line was, what of it its allocations in force put on charges, and the rest, held in advance; and
     * the advance of them all.
     *
     * @return array{rows: list<array{receipt: string, received: string, method: string, reference: string, paid: string, allocated: string, advance: string, voided: bool}>, advance: Money}
     */
    private static function payments(Student $student): array
    {
        // One read: the student's lines, newest first, with their payment's columns and what is on charges.
        $rows = FeePaymentLine::query()->where('fee_payment_lines.student_id', $student->id)
            ->join('fee_payments', 'fee_payments.id', '=', 'fee_payment_lines.fee_payment_id')
            ->leftJoinSub(Outstanding::allocatedPerLine(), 'p', 'p.fee_payment_line_id', '=', 'fee_payment_lines.id')
            ->orderByDesc('fee_payments.received_on')->orderByDesc('fee_payments.id')
            ->select('fee_payment_lines.amount', 'fee_payments.receipt_no', 'fee_payments.received_on', 'fee_payments.method', 'fee_payments.bank_ref', 'fee_payments.voided_at')
            ->selectRaw('coalesce(p.allocated, 0)::bigint as allocated')->toBase()->get();

        $lines = [];
        $advance = Money::zero();
        foreach ($rows as $row) {
            /** @var object{amount: int|string, receipt_no: string, received_on: string, method: string, bank_ref: string|null, voided_at: string|null, allocated: int|string} $row */
            $paid = Money::chhetrum((int) $row->amount);
            $toCharges = Money::chhetrum((int) $row->allocated);
            $held = $paid->minus($toCharges);
            $advance = $advance->plus($held);
            $lines[] = [
                'receipt' => $row->receipt_no,
                'received' => CarbonImmutable::parse($row->received_on)->translatedFormat(Column::DATE_FORMAT),
                'method' => (string) __('fees.payment.method.'.$row->method),
                'reference' => $row->bank_ref ?? '',
                'paid' => $paid->format(),
                'allocated' => $toCharges->format(),
                'advance' => $held->format(),
                'voided' => $row->voided_at !== null,
            ];
        }

        return ['rows' => $lines, 'advance' => $advance];
    }

    /**
     * @return array{setUp: bool, onDefaults: bool, period: string, kind: string, plans: list<array{from: string, plan: string}>, heads: list<array{head: string, from: string, to: string}>}
     */
    private static function fees(FeeEnrolmentView $fees): array
    {
        return [
            'setUp' => $fees->feeEnrolmentId !== null,
            'onDefaults' => $fees->onDefaults,
            'period' => $fees->periodLabel(),
            'kind' => $fees->kindLabel(),
            'plans' => array_map(fn (array $row): array => ['from' => MonthLabels::month($row['from']), 'plan' => FeeEnrolmentView::planLabel($row['plan'])], $fees->plans),
            'heads' => array_map(fn (array $row): array => ['head' => $row['head'], 'from' => MonthLabels::month($row['from']), 'to' => $row['to'] === null ? '' : MonthLabels::month($row['to'])], $fees->heads),
        ];
    }
}
