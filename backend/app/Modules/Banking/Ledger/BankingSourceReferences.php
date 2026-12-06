<?php

declare(strict_types=1);

namespace App\Modules\Banking\Ledger;

use App\Modules\Banking\Models\MoneyTransfer;
use App\Modules\Banking\Posting\TransferRecorded;
use App\Modules\Ledger\Contracts\SourceReferences;
use Illuminate\Support\Str;

/** The bank references of transfers (plan F3a, M2): the deposit slip or journal number as keyed (`reference_key`). */
final readonly class BankingSourceReferences implements SourceReferences
{
    public function referenceKeys(string $sourceType, array $sourceIds): array
    {
        $ids = array_values(array_filter($sourceIds, Str::isUuid(...)));
        if ($sourceType !== TransferRecorded::SOURCE_TYPE || $ids === []) {
            return [];
        }

        $keys = [];
        foreach (MoneyTransfer::query()->whereIn('id', $ids)->whereNotNull('reference_key')->get(['id', 'reference_key']) as $transfer) {
            if ($transfer->reference_key !== null) {
                $keys[$transfer->id] = $transfer->reference_key;
            }
        }

        return $keys;
    }
}
