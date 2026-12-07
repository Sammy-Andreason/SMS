<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\SourceReferences;
use App\Modules\Ledger\Models\OutstandingItem;
use App\Platform\Database\IdChunks;
use App\Platform\Support\ReferenceKey;

/**
 * The bank references of the ledger's own sources (Phase F review I-3): an item outstanding at switch-over, by the
 * cheque or deposit number the accountant typed, so the matcher meets it when it presents.
 */
final readonly class LedgerSourceReferences implements SourceReferences
{
    public function referenceKeys(array $idsByType): array
    {
        $keys = [];
        foreach (IdChunks::of($idsByType[OutstandingItem::SOURCE_TYPE] ?? []) as $chunk) {
            foreach (OutstandingItem::query()->whereIn('id', $chunk)->whereNotNull('reference')->get(['id', 'reference']) as $item) {
                $key = ReferenceKey::of($item->reference);
                if ($key !== null) {
                    $keys[OutstandingItem::SOURCE_TYPE][$item->id] = $key;
                }
            }
        }

        return $keys;
    }
}
