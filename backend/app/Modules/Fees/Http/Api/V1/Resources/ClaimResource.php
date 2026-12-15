<?php

declare(strict_types=1);

namespace App\Modules\Fees\Http\Api\V1\Resources;

use App\Modules\Fees\Models\FeePaymentClaim;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payment claim for the parent app (F4): what was sent and where it stands. The screenshot is not returned (the
 * parent has it); a confirmed claim names its receipt, and whether that payment was voided since.
 *
 * @property FeePaymentClaim $resource
 */
final class ClaimResource extends JsonResource
{
    /** @var string|null */
    public static $wrap = null;

    /**
     * @return array{id: string, amount: string, method: string, journal_number: string, paid_on: string, note: string|null, status: string, sent_at: string, receipt_no: string|null, payment_voided: bool, reject_reason: string|null}
     */
    public function toArray(Request $request): array
    {
        $claim = $this->resource;
        $payment = $claim->payment;

        return [
            'id' => $claim->id,
            'amount' => $claim->amount->formatPlain(),
            /** `mbob` or `mpay`. */
            'method' => $claim->method->value,
            /** As typed, trimmed. */
            'journal_number' => $claim->journal_number,
            /** The day paid, Y-m-d. */
            'paid_on' => $claim->paid_on->toDateString(),
            'note' => $claim->note,
            /** `waiting`, `confirmed` or `rejected`. */
            'status' => $claim->status->value,
            'sent_at' => $claim->sent_at->toIso8601String(),
            /** The receipt it was recorded as, once confirmed. */
            'receipt_no' => $payment?->receipt_no,
            /** Whether the payment it was confirmed as was voided since. */
            'payment_voided' => $payment?->voided_at !== null,
            /** Why accounts could not match it, once rejected. */
            'reject_reason' => $claim->reject_reason,
        ];
    }
}
