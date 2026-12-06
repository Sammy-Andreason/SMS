<?php

declare(strict_types=1);

namespace App\Modules\Fees\Ledger;

use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Posting\RefundPaid;
use App\Modules\Ledger\Contracts\SourceReferences;
use App\Platform\Support\ReferenceKey;
use Illuminate\Support\Str;

/**
 * The bank references of fee payments and refunds, for Banking's matcher (plan F3a, M2): a payment's bank journal or
 * cheque number as Fees keys it (`bank_ref_key`); a refund's transfer or cheque number (`reference`), keyed the same way
 * (ReferenceKey). Cash has none.
 */
final readonly class FeesSourceReferences implements SourceReferences
{
    public function referenceKeys(string $sourceType, array $sourceIds): array
    {
        $ids = array_values(array_filter($sourceIds, Str::isUuid(...)));
        if ($ids === []) {
            return [];
        }

        $keys = [];
        if ($sourceType === PaymentRecorded::SOURCE_TYPE) {
            foreach (FeePayment::query()->whereIn('id', $ids)->whereNotNull('bank_ref_key')->get(['id', 'bank_ref_key']) as $payment) {
                if ($payment->bank_ref_key !== null) {
                    $keys[$payment->id] = $payment->bank_ref_key;
                }
            }
        }
        if ($sourceType === RefundPaid::SOURCE_TYPE) {
            foreach (FeeRefund::query()->whereIn('id', $ids)->whereNotNull('reference')->get(['id', 'reference']) as $refund) {
                $key = ReferenceKey::of($refund->reference);
                if ($key !== null) {
                    $keys[$refund->id] = $key;
                }
            }
        }

        return $keys;
    }
}
