<?php

declare(strict_types=1);

namespace App\Modules\Fees\Ledger;

use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Posting\DepositRefundPaid;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Posting\RefundPaid;
use App\Modules\Ledger\Contracts\SourceReferences;
use App\Platform\Database\IdChunks;
use App\Platform\Support\ReferenceKey;

/**
 * The bank references of fee payments and refunds, for Banking's matcher (plan F3a, M2): a payment's bank journal or
 * cheque number as Fees keys it (`bank_ref_key`), and a security deposit's the same way (pilot plan B2.2a); a refund's transfer or cheque number (`reference`), keyed the same way
 * (ReferenceKey), and a deposit release's refund the same way (pilot plan B2.5). Cash has none.
 */
final readonly class FeesSourceReferences implements SourceReferences
{
    public function referenceKeys(array $idsByType): array
    {
        $keys = [];
        foreach (IdChunks::of($idsByType[PaymentRecorded::SOURCE_TYPE] ?? []) as $chunk) {
            foreach (FeePayment::query()->whereIn('id', $chunk)->whereNotNull('bank_ref_key')->get(['id', 'bank_ref_key']) as $payment) {
                $keys[PaymentRecorded::SOURCE_TYPE][$payment->id] = (string) $payment->bank_ref_key;
            }
        }
        foreach (IdChunks::of($idsByType[DepositReceived::SOURCE_TYPE] ?? []) as $chunk) {
            foreach (FeeDeposit::query()->whereIn('id', $chunk)->whereNotNull('bank_ref_key')->get(['id', 'bank_ref_key']) as $deposit) {
                $keys[DepositReceived::SOURCE_TYPE][$deposit->id] = (string) $deposit->bank_ref_key;
            }
        }
        foreach (IdChunks::of($idsByType[RefundPaid::SOURCE_TYPE] ?? []) as $chunk) {
            foreach (FeeRefund::query()->whereIn('id', $chunk)->whereNotNull('reference')->get(['id', 'reference']) as $refund) {
                $key = ReferenceKey::of($refund->reference);
                if ($key !== null) {
                    $keys[RefundPaid::SOURCE_TYPE][$refund->id] = $key;
                }
            }
        }

        foreach (IdChunks::of($idsByType[DepositRefundPaid::SOURCE_TYPE] ?? []) as $chunk) {
            foreach (FeeDepositRelease::query()->whereIn('id', $chunk)->whereNotNull('reference')->get(['id', 'reference']) as $release) {
                $key = ReferenceKey::of($release->reference);
                if ($key !== null) {
                    $keys[DepositRefundPaid::SOURCE_TYPE][$release->id] = $key;
                }
            }
        }

        return $keys;
    }
}
