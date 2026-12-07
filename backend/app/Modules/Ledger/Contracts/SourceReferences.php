<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/**
 * The bank reference keys of the documents behind journal lines (plan F3a, M2): how Banking's matcher meets a
 * statement line with the fee payment, bill payment or transfer its reference names, reading none of those modules.
 * Each module tags its implementation TAG and answers for its own source types only.
 * A key is always Platform\Support\ReferenceKey::of() of what was typed.
 */
interface SourceReferences
{
    /** The container tag every implementation is registered under. */
    public const string TAG = 'ledger.source_references';

    /**
     * The reference keys of the documents in $idsByType (source type => source ids, as journals carry them), by source
     * type, then source id: only the types this module answers, and only documents that have a key. One call per
     * implementation for a whole run; an implementation reads its ids in chunks (Platform\Database\IdChunks).
     *
     * @param  array<string, list<string>>  $idsByType
     * @return array<string, array<string, string>>
     */
    public function referenceKeys(array $idsByType): array;
}
