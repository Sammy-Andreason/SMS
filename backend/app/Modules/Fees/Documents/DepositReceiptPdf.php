<?php

declare(strict_types=1);

namespace App\Modules\Fees\Documents;

use App\Modules\Fees\Models\FeeDeposit;
use App\Platform\Money\AmountInWords;
use App\Platform\Reporting\PdfRenderer;
use App\Platform\Settings\PlatformSettings;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Table\Column;

/**
 * A security deposit's receipt (pilot plan B2.2b; spec 4.1), A5, on the fee receipt's frame (reporting::pdf.layout:
 * the school's name, logo and address, and the title): "Security deposit receipt", the DEP- number and the bank's date
 * (and the entry date when a closed month moved it), the student with their class and admission number, the amount in
 * figures and words, the method and the journal (or cheque) number, who paid, the refund terms ("Refundable when the
 * student leaves, less damages and unpaid fees.") and who received it, its recorder, also named as who printed it.
 *
 * A voided deposit's receipt keeps its number and is marked VOID, with when, by whom and why, and is printed by
 * whoever prints it (as Documents\VoidReceiptPdf). Rendered when asked and never stored (R23): the deposit's rows are
 * the receipt. printHtml() is the same receipt as a web page, from the same rows and the same frame.
 */
final readonly class DepositReceiptPdf
{
    public const string VIEW = 'fees::pdf.deposit-receipt';

    public function __construct(private PdfRenderer $renderer, private Settings $settings, private SchoolClock $clock) {}

    public function render(FeeDeposit $deposit): string
    {
        return $this->renderer->render(self::VIEW, $this->contents($deposit));
    }

    /** The receipt as a web page, as the PDF shows it. */
    public function printHtml(FeeDeposit $deposit): string
    {
        return $this->renderer->html(self::VIEW, $this->contents($deposit));
    }

    /**
     * The view's data, from the deposit's row.
     *
     * @return array<string, mixed>
     */
    private function contents(FeeDeposit $deposit): array
    {
        $deposit->loadMissing(['student', 'recordedBy']);
        $recorder = $deposit->recordedBy->display_name;
        $void = $deposit->voidedNote($this->clock);

        $contents = [
            'title' => (string) __($void === null ? 'fees.deposit.receipt.title' : 'fees.deposit.receipt.void_title'),
            'paper' => 'a5',
            'printedBy' => $recorder,
            'address' => $this->settings->list(PlatformSettings::ADDRESS_LINES),
            'receiptNo' => $deposit->receipt_no,
            'date' => $deposit->received_on->translatedFormat(Column::DATE_FORMAT),
            'enteredOn' => $deposit->entry_date->equalTo($deposit->received_on) ? null : $deposit->entry_date->translatedFormat(Column::DATE_FORMAT),
            'student' => $deposit->student->fullName(),
            'admissionNo' => $deposit->student->admission_no,
            'class' => ReceiptPdf::classesOn([$deposit->student_id], $deposit->received_on)[$deposit->student_id] ?? '',
            'amount' => $deposit->amount->format(),
            'inWords' => AmountInWords::english($deposit->amount),
            'method' => (string) __('fees.payment.method.'.$deposit->method->value),
            'reference' => $deposit->bank_ref,
            'payer' => $deposit->payer_name,
            'receivedBy' => $recorder,
            'void' => $void,
        ];
        if ($void !== null) {
            // A VOID copy is printed by whoever prints it (as VoidReceiptPdf).
            unset($contents['printedBy']);
        }

        return $contents;
    }
}
