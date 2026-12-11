<?php

declare(strict_types=1);

namespace App\Modules\Website;

use App\Platform\Http\FieldError;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The order of a set the editor arranges with Up and Down (albums, Our People groups, a group's people): each row
 * takes its place in the ids given as its `position` (1, 2, ...).
 */
final class Positions
{
    /**
     * Refuses with $mismatch a list that can never be a whole set: empty, or with an id twice. The reorders call it
     * before their transaction, so such a list locks no row and is refused in words even when the set is gone (WR103).
     *
     * @param  list<string>  $ids
     */
    public static function refuseMalformed(array $ids, FieldError $mismatch): void
    {
        if ($ids === [] || count(array_unique($ids)) !== count($ids)) {
            throw $mismatch;
        }
    }

    /**
     * Puts $rows (the whole set, locked, keyed by id) in the order of $ids, saving only the rows that move. $ids must
     * be exactly the set's ids, each once; anything else (one left out, one twice, one gone or another school's)
     * throws $mismatch and changes nothing.
     *
     * @template TModel of Model
     *
     * @param  Collection<array-key, TModel>  $rows
     * @param  list<string>  $ids
     */
    public static function apply(Collection $rows, array $ids, FieldError $mismatch): void
    {
        $given = $ids;
        sort($given);
        if ($ids === [] || $rows->keys()->sort()->values()->all() !== $given) {
            throw $mismatch;
        }

        foreach ($ids as $index => $id) {
            $row = $rows->get($id) ?? throw $mismatch;
            if ($row->getAttribute('position') !== $index + 1) {
                $row->setAttribute('position', $index + 1);
                $row->save();
            }
        }
    }
}
