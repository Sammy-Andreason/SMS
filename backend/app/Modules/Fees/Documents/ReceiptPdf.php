<?php

declare(strict_types=1);

namespace App\Modules\Fees\Documents;

use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\Queries\PlanDiscountOffers;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Platform\Money\AmountInWords;
use App\Platform\Money\Money;
use App\Platform\Reporting\PdfRenderer;
use App\Platform\Settings\PlatformSettings;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * A payment's receipt (D29), A5: the school's name, logo and address; the receipt number and the bank's date (and
 * the entry date when a closed month moved it, D19); per student line, the student, their class and admission
 * number, what the line paid for at receipt (each charge, by head and month) and what it holds in advance, and what
 * the student still owes; the amount in figures and words; the method and the journal (or cheque) number; and who
 * received it, its recorder, also named as who printed it, so a copy the retry job renders reads the same.
 *
 * What is still owed is read when the receipt is rendered, and labelled so ("still owed when printed"): right after
 * the payment commits (RenderReceipt) it is the balance after this payment; a copy the retry job renders later shows
 * the balance then. The stored PDF is the receipt from then on (a reprint is that file). printHtml() is the same
 * receipt as a web page, from the same rows and the same frame (PdfRenderer::html), while no PDF is stored.
 */
final readonly class ReceiptPdf
{
    public const string VIEW = 'fees::pdf.receipt';

    public function __construct(private PdfRenderer $renderer, private Settings $settings) {}

    public function render(FeePayment $payment): string
    {
        return $this->renderer->render(self::VIEW, $this->contents($payment));
    }

    /** The receipt as a web page, as the PDF shows it. */
    public function printHtml(FeePayment $payment): string
    {
        return $this->renderer->html(self::VIEW, $this->contents($payment));
    }

    /** The file name the receipt is stored and downloaded under. */
    public static function fileName(FeePayment $payment): string
    {
        return $payment->receipt_no.'.pdf';
    }

    /**
     * The view's data, from the payment's rows (VoidReceiptPdf adds its VOID marks to the same).
     *
     * @return array<string, mixed>
     */
    public function contents(FeePayment $payment): array
    {
        $payment->loadMissing(['lines.student', 'lines.allocations.charge', 'recordedBy']);
        $lines = $payment->lines->sortBy(fn (FeePaymentLine $line): string => $line->student->fullName().' '.$line->id);
        $studentIds = array_values($lines->map(fn (FeePaymentLine $line): string => $line->student_id)->all());
        $owed = Outstanding::totals(Outstanding::openCharges($studentIds, withOffers: false));
        // A live offer beside what is still owed (final review B, M11; ruling C-10's wording), as of the day it is drawn.
        $offers = PlanDiscountOffers::byStudent($studentIds, CalendarDay::of(app(SchoolClock::class)->today()));
        $classes = self::classesOn($studentIds, $payment->received_on);

        $students = [];
        foreach ($lines as $line) {
            $atReceipt = $line->allocations->filter(fn (FeeAllocation $allocation): bool => $allocation->at_receipt)->sortBy('id');
            $allocated = Money::sum($atReceipt->map(fn (FeeAllocation $allocation): Money => $allocation->amount));
            $students[] = [
                'name' => $line->student->fullName(),
                'admissionNo' => $line->student->admission_no,
                'class' => $classes[$line->student_id] ?? '',
                'paidFor' => array_values($atReceipt->map(fn (FeeAllocation $allocation): array => ['charge' => $allocation->charge->description, 'amount' => $allocation->amount->format()])->all()),
                'advance' => $line->amount->minus($allocated)->format(),
                'hasAdvance' => ! $line->amount->equals($allocated),
                'amount' => $line->amount->format(),
                'stillOwed' => ($owed[$line->student_id] ?? Money::zero())->format(),
                'offer' => $offers[$line->student_id] ?? null,
            ];
        }

        $recorder = $payment->recordedBy->display_name;

        return [
            'title' => (string) __('fees.receipt.title'),
            'paper' => 'a5',
            'printedBy' => $recorder,
            'address' => $this->settings->list(PlatformSettings::ADDRESS_LINES),
            'receiptNo' => $payment->receipt_no,
            'date' => $payment->received_on->translatedFormat(Column::DATE_FORMAT),
            'enteredOn' => $payment->entry_date->equalTo($payment->received_on) ? null : $payment->entry_date->translatedFormat(Column::DATE_FORMAT),
            'students' => $students,
            'total' => $payment->amount->format(),
            'inWords' => AmountInWords::english($payment->amount),
            'method' => (string) __('fees.payment.method.'.$payment->method->value),
            'reference' => $payment->bank_ref,
            'payer' => $payment->payer_name,
            'receivedBy' => $recorder,
        ];
    }

    /**
     * Each student's class and section on the bank's date (their newest enrolment not void that started by then, its
     * placement covering the date, else its latest), or its class alone; read for all the lines at once. The deposit
     * receipt (DepositReceiptPdf) asks it too.
     *
     * @param  list<string>  $studentIds
     * @return array<string, string> by student id
     */
    public static function classesOn(array $studentIds, CarbonImmutable $bankDate): array
    {
        $day = $bankDate->toDateString();
        $enrolments = Enrolment::query()->whereIn('student_id', $studentIds)->where('status', '<>', EnrolmentStatus::Void->value)
            ->whereHas('academicYear', fn (Builder $year) => $year->where('starts_on', '<=', $day))
            ->with(['academicYear', 'schoolClass', 'placements.section.schoolClass'])->get()
            ->sortByDesc(fn (Enrolment $enrolment): string => $enrolment->academicYear->starts_on->toDateString());

        $classes = [];
        foreach ($enrolments as $enrolment) {
            if (isset($classes[$enrolment->student_id])) {
                continue;
            }
            $placement = $enrolment->placements->first(fn (EnrolmentPlacement $placement): bool => $placement->covers($day))
                ?? $enrolment->placements->sortByDesc('starts_on')->first();
            $classes[$enrolment->student_id] = $placement?->section->label() ?? ($enrolment->schoolClass->name ?? '');
        }

        return $classes;
    }
}
