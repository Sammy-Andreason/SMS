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
}
