<?php

declare(strict_types=1);

namespace App\Modules\Payables\Support;

use App\Modules\Payables\Models\Supplier;
use App\Platform\Ui\Contracts\PartyLabel;
use Illuminate\Support\Str;

/**
 * The names of the suppliers accounts payable's lines carry (manifest `partyLabels`): the supplier's name, archived or
 * not (an old line keeps its name, and a supplier archived after its opening figure is still the party it was). One
 * read for the list, in the current school: another school's supplier is none here, so never named, and a manual
 * journal line naming it is refused as an unknown party (Ui\PartyLabels::known).
 */
final class PayablesPartyLabels implements PartyLabel
{
    /** Ledger's PartyKind value for a supplier. */
    public const string SUPPLIER = 'supplier';

    public function labels(string $kind, array $ids): array
    {
        $ids = array_values(array_filter($ids, Str::isUuid(...)));
        if ($kind !== self::SUPPLIER || $ids === []) {
            return [];
        }

        $labels = [];
        foreach (Supplier::query()->whereKey($ids)->get(['id', 'name']) as $supplier) {
            $labels[$supplier->id] = $supplier->name;
        }

        return $labels;
    }
}
