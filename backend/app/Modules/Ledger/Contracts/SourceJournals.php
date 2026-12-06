<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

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
     * journal() for many sources of one type and event at once, by source id; those with none (or no uuid) are left
     * out: how a module dates a fact by its journal where the fact keeps no day of its own (a void, which lands on the
     * original's date while its month is open, else on the day voided), and how an Action finds the journals it
     * reverses together (a fee payment's later journals, C9). One plain read.
     *
     * @param  list<string>  $sourceIds
     * @return array<string, JournalRef>
     */
    public function journals(string $sourceType, array $sourceIds, string $sourceEvent): array;

    /**
     * The journal posted for the source key ($sourceType, $sourceId, $sourceEvent), or null when there is none: what a
     * module's page links to (a bill's page, its journal: E2a), and how an Action finds the journal it reverses (its
     * own facts keep no journal id). One plain read, with no lock; it refuses nothing.
     */
    public function journal(string $sourceType, string $sourceId, string $sourceEvent): ?JournalRef;
}
