<?php

declare(strict_types=1);

namespace App\Modules\Fees\Http\Api\V1\Resources;

use App\Modules\Fees\ClaimStatus;
use App\Modules\Fees\Models\FeePaymentClaim;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payment claim for the parent app (F4): what was sent and where it stands. The screenshot is not returned (the
 * parent has it); a confirmed claim names its receipt, and whether that payment was voided since; a claim rejected
 * because it was already recorded names that receipt while the payment stands.
 *
 * @property FeePaymentClaim $resource
 */
final class ClaimResource extends JsonResource
{
    /** @var string|null */
    public static $wrap = null;

    /**
     * @return array{id: string, amount: string, method: string, journal_number: string, paid_on: string, note: string|null, status: 'waiting'|'confirmed'|'rejected'|'already_recorded', sent_at: string, receipt_no: string|null, payment_voided: bool, reject_reason: string|null}
     */
    public function toArray(Request $request): array
    {
        $claim = $this->resource;
        // A claim rejected as already recorded names that payment while it stands (P123, P125): it has a line for
        // this child (RejectPaymentClaim found it so, and a payment's lines never change), so it is in the child's
        // payments list already. Once voided, the claim reads as a plain rejection.
        $recorded = $claim->status === ClaimStatus::Rejected && $claim->recordedPayment?->voided_at === null
            ? $claim->recordedPayment : null;
        $payment = $claim->payment ?? $recorded;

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
            /**
             * `waiting`, `confirmed`, `rejected`, or `already_recorded`: rejected because the payment was already
             * recorded for this child, on the receipt given as `receipt_no`.
             */
            'status' => $recorded !== null ? 'already_recorded' : $claim->status->value,
            'sent_at' => $claim->sent_at->toIso8601String(),
            /** The receipt it was recorded as, once confirmed or found already recorded. */
            'receipt_no' => $payment?->receipt_no,
            /** Whether the payment it was confirmed as was voided since. */
            'payment_voided' => $payment?->voided_at !== null,
            /** Accounts' reason, once rejected or found already recorded. */
            'reject_reason' => $claim->reject_reason,
        ];
    }
}
