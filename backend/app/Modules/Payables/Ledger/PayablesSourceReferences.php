<?php

declare(strict_types=1);

namespace App\Modules\Payables\Ledger;

use App\Modules\Ledger\Contracts\SourceReferences;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\Posting\BillPaymentRecorded;
use Illuminate\Support\Str;

/**
 * The bank references of bill payments, for Banking's matcher (plan F3a, M2): the transfer or cheque number as the
 * payment keys it (`reference_key`, ReferenceKey). A cash payment has none. P13 credits the money account in one line
 * for the net amount, so one statement line meets one journal line.
 */
final readonly class PayablesSourceReferences implements SourceReferences
{
    public function referenceKeys(string $sourceType, array $sourceIds): array
    {
        $ids = array_values(array_filter($sourceIds, Str::isUuid(...)));
        if ($sourceType !== BillPaymentRecorded::SOURCE_TYPE || $ids === []) {
            return [];
        }

        $keys = [];
        foreach (BillPayment::query()->whereIn('id', $ids)->whereNotNull('reference_key')->get(['id', 'reference_key']) as $payment) {
            if ($payment->reference_key !== null) {
                $keys[$payment->id] = $payment->reference_key;
            }
        }

        return $keys;
    }
}
