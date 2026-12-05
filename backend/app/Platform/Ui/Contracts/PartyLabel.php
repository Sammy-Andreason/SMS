<?php

declare(strict_types=1);

namespace App\Platform\Ui\Contracts;

/**
 * A module's names for the parties a control account's lines carry (a student, a supplier, a member of staff), for
 * the ledger's screens and exports: the ledger keeps only a party's kind and id, and imports no module that knows
 * the name; and finds them by what is typed, for the party picker. A module lists its classes under `partyLabels` in
 * its manifest; PartyLabels asks each module that is on.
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

    /**
     * The parties of the kind $kind this module finds in the current school by $term as typed (a name, a number; taken
     * literally: Platform\Database\Like), at most $limit, by id with their labels as labels() gives them, for the
     * ledger's party picker (phase L review I1). Nothing typed, a kind that is not its, or nothing found: none. Never
     * another school's (each read is under row-level security). One read.
     *
     * @return array<string, string>
     */
    public function search(string $kind, string $term, int $limit): array;
}
