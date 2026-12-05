<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

use Carbon\CarbonImmutable;

/**
 * How many journals each document of a module has, by its source key: what a module's check that every document has
 * its journal, and no journal is without one, reads (C16's cross-check), since only the Ledger reads journals. A plain
 * read of the current school's books.
 */
interface SourceJournals
{
    /**
     * The journals of $sourceType: source id => source event => how many (one, when the books are right).
     *
     * @return array<string, array<string, int>>
     */
    public function counts(string $sourceType): array;

    /**
     * The day each of $sourceIds' journal for $sourceEvent was posted on (its entry date), by source id; those with
     * none are left out: how a module dates a fact by its journal where the fact keeps no day of its own (a payment's
     * void, which lands on the original's date while its month is open, else on the day voided). One plain read.
     *
     * @param  list<string>  $sourceIds
     * @return array<string, CarbonImmutable>
     */
    public function entryDates(string $sourceType, array $sourceIds, string $sourceEvent): array;

    /**
     * The journal posted for the source key ($sourceType, $sourceId, $sourceEvent), or null when there is none: what a
     * module's page links to (a bill's page, its journal: E2a). Poster::posted() answers the same, for an Action about to
     * reverse it; this is the screens' read. One plain read.
     */
    public function journal(string $sourceType, string $sourceId, string $sourceEvent): ?JournalRef;
}
