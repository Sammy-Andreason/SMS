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

    public function journals(string $sourceType, array $sourceIds, string $sourceEvent): array
    {
        $ids = array_values(array_filter($sourceIds, Str::isUuid(...)));
        $found = [];
        foreach ($ids === [] ? [] : Journal::query()->where('source_type', $sourceType)->whereIn('source_id', $ids)->where('source_event', $sourceEvent)->get(['id', 'journal_no', 'entry_date', 'source_id']) as $journal) {
            $found[$journal->source_id] = self::ref($journal);
        }

        return $found;
    }

    public function journal(string $sourceType, string $sourceId, string $sourceEvent): ?JournalRef
    {
        if (! Str::isUuid($sourceId)) {
            return null;
        }
        $journal = Journal::query()->where('source_type', $sourceType)->where('source_id', $sourceId)->where('source_event', $sourceEvent)->first(['id', 'journal_no', 'entry_date']);

        return $journal === null ? null : self::ref($journal);
    }

    private static function ref(Journal $journal): JournalRef
    {
        return new JournalRef($journal->id, $journal->journal_no, $journal->entry_date);
    }
}
