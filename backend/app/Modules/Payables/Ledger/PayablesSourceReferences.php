<?php

declare(strict_types=1);

namespace App\Modules\Payables\Ledger;

use App\Modules\Ledger\Contracts\SourceReferences;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\Posting\BillPaymentRecorded;
use App\Platform\Database\IdChunks;

/**
 * The bank references of bill payments, for Banking's matcher (plan F3a, M2): the transfer or cheque number as the
 * payment keys it (`reference_key`, ReferenceKey). A cash payment has none. P13 credits the money account in one line
 * for the net amount, so one statement line meets one journal line.
 */
final readonly class PayablesSourceReferences implements SourceReferences
{
    public function referenceKeys(array $idsByType): array
    {
        $keys = [];
        foreach (IdChunks::of($idsByType[BillPaymentRecorded::SOURCE_TYPE] ?? []) as $chunk) {
            foreach (BillPayment::query()->whereIn('id', $chunk)->whereNotNull('reference_key')->get(['id', 'reference_key']) as $payment) {
                $keys[BillPaymentRecorded::SOURCE_TYPE][$payment->id] = (string) $payment->reference_key;
            }
        }

        return $keys;
    }
}
