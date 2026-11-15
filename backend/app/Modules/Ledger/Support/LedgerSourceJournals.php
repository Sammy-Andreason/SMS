<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\Queries\BalanceQueries;

/** SourceJournals from the journals table. */
final readonly class LedgerSourceJournals implements SourceJournals
{
    public function counts(string $sourceType): array
    {
        return BalanceQueries::sourceCounts($sourceType);
    }
}
