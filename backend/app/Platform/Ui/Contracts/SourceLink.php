<?php

declare(strict_types=1);

namespace App\Platform\Ui\Contracts;

/**
 * A module's answer to "which page shows this source document?" for the journals screen (plan M1): the ledger links a
 * journal to the document it was posted from without importing the module that owns it. A module lists its classes
 * under `sourceLinks` in its manifest; SourceLinks asks each module that is on.
 */
interface SourceLink
{
    /** The page of the document $sourceId of $sourceType in the current school, or null when it is not this module's or not found. */
    public function url(string $sourceType, string $sourceId): ?string;

    /** The link's words for a document of $sourceType ("Open the receipt"), or null when the type is not this module's. */
    public function label(string $sourceType): ?string;
}
