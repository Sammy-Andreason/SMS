<?php

declare(strict_types=1);

namespace App\Platform\Ui\Contracts;

use App\Platform\Ui\LinkTarget;

/**
 * A module's answer to "which page shows this source document?" for the journals screen (plan M1): the ledger links a
 * journal to the document it was posted from without importing the module that owns it. A module lists its classes
 * under `sourceLinks` in its manifest; SourceLinks asks each module that is on.
 */
interface SourceLink
{
    /**
     * The page of the document $sourceId of $sourceType in the current school, as a named route with its parameters
     * (not the school) and the link's words; null when the type is not this module's or the document is not found.
     */
    public function link(string $sourceType, string $sourceId): ?LinkTarget;
}
