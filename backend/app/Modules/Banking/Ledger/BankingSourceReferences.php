<?php

declare(strict_types=1);

namespace App\Modules\Banking\Ledger;

use App\Modules\Banking\Models\MoneyTransfer;
use App\Modules\Banking\Posting\TransferRecorded;
use App\Modules\Ledger\Contracts\SourceReferences;
use App\Platform\Database\IdChunks;

/** The bank references of transfers (plan F3a, M2): the deposit slip or journal number as keyed (`reference_key`). */
final readonly class BankingSourceReferences implements SourceReferences
{
    public function referenceKeys(array $idsByType): array
    {
        $keys = [];
        foreach (IdChunks::of($idsByType[TransferRecorded::SOURCE_TYPE] ?? []) as $chunk) {
            foreach (MoneyTransfer::query()->whereIn('id', $chunk)->whereNotNull('reference_key')->get(['id', 'reference_key']) as $transfer) {
                $keys[TransferRecorded::SOURCE_TYPE][$transfer->id] = (string) $transfer->reference_key;
            }
        }

        return $keys;
    }
}
