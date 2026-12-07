<?php

declare(strict_types=1);

namespace App\Platform\Ui\Contracts;

use App\Platform\Ui\LinkTarget;

/**
 * A module's answer to "which page shows this source document?" for the journals screen (plan M1): the ledger links a
 * journal to the document it was posted from without importing the module that owns it. A module lists its classes
 * under `sourceLinks` in its manifest; SourceLinks asks each module that is on. Asked for many documents at once (a
 * screen listing many entries, phase F cleanup 3), so an answer reads its documents in a few reads, not one each.
 */
interface SourceLink
{
    /**
     * The pages of the documents $idsByType (source type => source ids) in the current school, each as a named route
     * with its parameters (not the school) and the link's words, by source type and id; a type that is not this
     * module's, or a document not found, is left out.
     *
     * @param  array<string, list<string>>  $idsByType
     * @return array<string, array<string, LinkTarget>>
     */
    public function links(array $idsByType): array;
}
