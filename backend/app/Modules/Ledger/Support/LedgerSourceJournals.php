<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Queries\BalanceQueries;
use Illuminate\Support\Str;

/** SourceJournals from the journals table. */
final readonly class LedgerSourceJournals implements SourceJournals
{
    public function counts(string $sourceType): array
    {
        return BalanceQueries::sourceCounts($sourceType);
    }

    public function entryDates(string $sourceType, array $sourceIds, string $sourceEvent): array
    {
        return BalanceQueries::sourceDates($sourceType, array_values(array_filter($sourceIds, Str::isUuid(...))), $sourceEvent);
    }

    public function journal(string $sourceType, string $sourceId, string $sourceEvent): ?JournalRef
    {
        if (! Str::isUuid($sourceId)) {
            return null;
        }
        $journal = Journal::query()->where('source_type', $sourceType)->where('source_id', $sourceId)->where('source_event', $sourceEvent)->first(['id', 'journal_no', 'entry_date']);

        return $journal === null ? null : new JournalRef($journal->id, $journal->journal_no, $journal->entry_date);
    }
}
