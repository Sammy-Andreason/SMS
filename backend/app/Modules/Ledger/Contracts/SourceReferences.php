<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/**
 * The bank reference keys of the documents behind journal lines (plan F3a, M2): how Banking's matcher meets a
 * statement line with the fee payment, bill payment or transfer its reference names, reading none of those modules.
 * Each module tags its implementation TAG and answers for its own source types only (an empty array for any other).
 * A key is always Platform\Support\ReferenceKey::of() of what was typed.
 */
interface SourceReferences
{
    /** The container tag every implementation is registered under. */
    public const string TAG = 'ledger.source_references';

    /**
     * The reference key of each of $sourceIds of $sourceType that has one, by source id.
     *
     * @param  list<string>  $sourceIds
     * @return array<string, string>
     */
    public function referenceKeys(string $sourceType, array $sourceIds): array;
}
