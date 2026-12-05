<?php

declare(strict_types=1);

namespace App\Modules\Payables\Support;

use App\Modules\Payables\Models\Supplier;
use App\Platform\Database\Like;
use App\Platform\Ui\Contracts\PartyLabel;
use Illuminate\Database\Eloquent\Builder;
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

        return self::names(Supplier::query()->whereKey($ids));
    }

    /**
     * The suppliers not archived whose name holds every word of $term, by name, at most $limit (the party picker:
     * phase L review I1; an archived supplier is still named, but no longer offered).
     */
    public function search(string $kind, string $term, int $limit): array
    {
        if ($kind !== self::SUPPLIER || Like::term($term) === '' || $limit < 1) {
            return [];
        }

        return self::names(Supplier::query()->live()->where(function (Builder $query) use ($term): void {
            foreach (Like::words($term) as $word) {
                $query->where('name', 'ilike', Like::containing($word));
            }
        })->orderBy('name')->orderBy('id')->limit($limit));
    }

    /**
     * The suppliers $query finds, by id, with their names.
     *
     * @param  Builder<Supplier>  $query
     * @return array<string, string>
     */
    private static function names(Builder $query): array
    {
        $labels = [];
        foreach ($query->get(['id', 'name']) as $supplier) {
            $labels[$supplier->id] = $supplier->name;
        }

        return $labels;
    }
}
