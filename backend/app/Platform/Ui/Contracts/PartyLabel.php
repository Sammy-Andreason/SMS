<?php

declare(strict_types=1);

namespace App\Platform\Ui\Contracts;

/**
 * A module's names for the parties a control account's lines carry (a student, a supplier, a member of staff), for
 * the ledger's screens and exports: the ledger keeps only a party's kind and id, and imports no module that knows
 * the name. A module lists its classes under `partyLabels` in its manifest; PartyLabels asks each module that is on.
 */
interface PartyLabel
{
    /**
     * The label of each of $ids of the party kind $kind (`student`, `supplier`, `staff`: Ledger's PartyKind values)
     * that this module names in the current school, by id; an id it does not know, or a kind that is not its, is left
     * out. One read for the whole list.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public function labels(string $kind, array $ids): array;
}
