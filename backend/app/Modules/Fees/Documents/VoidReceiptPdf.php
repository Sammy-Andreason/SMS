<?php

declare(strict_types=1);

namespace App\Modules\Fees\Documents;

use App\Modules\Fees\Models\FeePayment;
use App\Platform\Reporting\PdfRenderer;
use App\Platform\Tenancy\SchoolClock;
use LogicException;

/**
 * A voided payment's receipt (design 3.6, D20; plan N4): the receipt as ReceiptPdf renders it, from the payment's
 * frozen rows, with its number kept, VOID across it, and when, by whom and why it was voided. Rendered on demand
 * (the print route serves it for every voided payment) and never stored: the stored original stays as it was.
 * Printed by whoever prints it.
 */
final readonly class VoidReceiptPdf
{
    public function __construct(private PdfRenderer $renderer, private ReceiptPdf $receipt, private SchoolClock $clock) {}

    public function render(FeePayment $payment): string
    {
        $note = $payment->voidedNote($this->clock) ?? throw new LogicException('Only a voided payment has a VOID copy.');
        $contents = $this->receipt->contents($payment);
        unset($contents['printedBy']);

        return $this->renderer->render(ReceiptPdf::VIEW, [...$contents, 'title' => (string) __('fees.receipt.void_title'), 'void' => $note]);
    }
}
