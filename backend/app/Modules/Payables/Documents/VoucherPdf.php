<?php

declare(strict_types=1);

namespace App\Modules\Payables\Documents;

use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\Models\BillPaymentAllocation;
use App\Platform\Money\AmountInWords;
use App\Platform\Reporting\PdfRenderer;
use App\Platform\Settings\PlatformSettings;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Table\Column;

/**
 * A payment voucher (design 3.9, 8.2; plan E3; D28), A5: the school's name, logo and address (the PDF frame); the
 * voucher number and the day paid (and the entry date when a closed month moved it); the supplier, their tax number
 * and bank, the account shown by its last four characters only ("ending 6789", never the whole number); each bill paid
 * (the supplier's number, its date, what it was for, how much of it); the method and the transfer or cheque number;
 * what it settles, the tax deducted and the amount paid, in figures and words; and who recorded it, also named as who
 * printed it, so a copy the retry job renders reads the same. A voided payment's copy (rendered on demand from the
 * payment's page, never stored) carries the void line and VOID across the page; the payment's page shows contents().
 * The supplier's name, tax number and bank ending are read from the supplier as it is now (Phase E review m9): the
 * stored original is rendered right after the payment commits, but a copy the retry job renders after a supplier edit,
 * and every VOID copy, shows the details as edited.
 */
final readonly class VoucherPdf
{
    public const string VIEW = 'payables::pdf.voucher';

    public function __construct(private PdfRenderer $renderer, private Settings $settings, private SchoolClock $clock) {}

    public function render(BillPayment $payment): string
    {
        return $this->renderer->render(self::VIEW, $this->contents($payment));
    }

    /** The file name the voucher is stored and downloaded under. */
    public static function fileName(BillPayment $payment): string
    {
        return $payment->voucher_no.'.pdf';
    }

    /**
     * The view's data, from the payment's rows (the payment's page shows the same).
     *
     * @return array<string, mixed>
     */
    public function contents(BillPayment $payment): array
    {
        $payment->loadMissing(['supplier', 'allocations.bill', 'recordedBy']);
        $recorder = $payment->recordedBy->display_name;
        $supplier = $payment->supplier;
        $allocations = $payment->allocations->sortBy(fn (BillPaymentAllocation $allocation): string => $allocation->bill->bill_date->toDateString().' '.$allocation->bill_id);

        return [
            'title' => (string) __('payables.voucher.title'),
            'paper' => 'a5',
            'printedBy' => $recorder,
            'address' => $this->settings->list(PlatformSettings::ADDRESS_LINES),
            'voucherNo' => $payment->voucher_no,
            'date' => $payment->paid_on->translatedFormat(Column::DATE_FORMAT),
            'enteredOn' => $payment->entry_date->equalTo($payment->paid_on) ? null : $payment->entry_date->translatedFormat(Column::DATE_FORMAT),
            'supplier' => $supplier->name,
            'taxNo' => $supplier->tax_no,
            'bank' => self::bankOf($supplier->bank_name, $supplier->account_no_last4),
            'bills' => array_values($allocations->map(fn (BillPaymentAllocation $allocation): array => [
                'id' => $allocation->bill_id,
                'number' => $allocation->bill->supplier_bill_no ?? (string) __('payables.bill.no_number'),
                'date' => $allocation->bill->bill_date->translatedFormat(Column::DATE_FORMAT),
                'description' => $allocation->bill->description,
                'amount' => $allocation->amount->format(),
            ])->all()),
            'settled' => $payment->settled()->format(),
            'withheld' => $payment->withheld_amount->isPositive() ? $payment->withheld_amount->format() : null,
            'total' => $payment->amount->format(),
            'inWords' => AmountInWords::english($payment->amount),
            'method' => (string) __('payables.payment.method.'.$payment->method->value),
            'reference' => $payment->reference,
            'recordedBy' => $recorder,
            'void' => $payment->voidedNote($this->clock),
        ];
    }

    /**
     * "Bank of Bhutan, ending 6789": the supplier's bank and the last four characters of the account only; null
     * when neither is known.
     */
    public static function bankOf(?string $bankName, ?string $last4): ?string
    {
        $ending = $last4 === null ? null : (string) __('payables.suppliers.ending', ['last4' => $last4]);
        $parts = array_values(array_filter([$bankName, $ending], fn (?string $part): bool => $part !== null && $part !== ''));

        return $parts === [] ? null : implode(', ', $parts);
    }
}
