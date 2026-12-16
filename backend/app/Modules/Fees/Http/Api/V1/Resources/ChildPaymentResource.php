<?php

declare(strict_types=1);

namespace App\Modules\Fees\Http\Api\V1\Resources;

use App\Modules\Fees\Http\Api\V1\ChildGuard;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Queries\ChildFees;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of a child's payments for the parent app: the child's line of it (ChildFees::paymentLines, its payment and that
 * payment's lines loaded). The caller's children are read once per request (ChildFeesController puts them on the
 * request as MY_CHILDREN), for `receipt_available`.
 *
 * @property FeePaymentLine $resource
 */
final class ChildPaymentResource extends JsonResource
{
    /** The request attribute holding the caller's current children (list<string>). */
    public const string MY_CHILDREN = 'fees.my_children';

    /** @var string|null */
    public static $wrap = null;

    /**
     * @return array{payment_id: string, receipt_no: string, received_on: string, method: string, journal_number: string|null, amount: string, payment_amount: string, covers_other_children: bool, voided: bool, receipt_available: bool}
     */
    public function toArray(Request $request): array
    {
        $line = $this->resource;
        $payment = $line->payment;
        $mine = $request->attributes->get(self::MY_CHILDREN);
        $mine = is_array($mine) ? array_values(array_filter($mine, 'is_string')) : ChildGuard::children();
        // A line for a child not the caller's: the whole payment less this child's part is that child's (P107).
        $othersInIt = $payment->lines->contains(fn (FeePaymentLine $other): bool => ! in_array($other->student_id, $mine, true));

        return [
            'payment_id' => $payment->id,
            'receipt_no' => $payment->receipt_no,
            /** The day the money was paid (the bank's date), Y-m-d. */
            'received_on' => $payment->received_on->toDateString(),
            /** `cash`, `cheque`, `mbob`, `mpay` or `bank_transfer`. */
            'method' => $payment->method->value,
            /** The bank's journal number or the cheque number, as typed; null for cash. */
            'journal_number' => $payment->bank_ref,
            /** The child's part of the payment. */
            'amount' => $line->amount->formatPlain(),
            /** The whole payment; the child's part (as `amount`) when it also paid for a child not the caller's. */
            'payment_amount' => ($othersInIt ? $line->amount : $payment->amount)->formatPlain(),
            /** Whether the payment also paid for another child (a sibling, or another family's). */
            'covers_other_children' => $payment->lines->contains(fn (FeePaymentLine $other): bool => $other->student_id !== $line->student_id),
            'voided' => $payment->voided_at !== null,
            /** Whether `.../receipt` gives a link: the payment stands and names only the caller's children. */
            'receipt_available' => ChildFees::receiptBlocker($payment, $mine) === null,
        ];
    }
}
