<?php

declare(strict_types=1);

namespace App\Modules\Website;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * The web address of a post or an event (website plan W6, W7): the title's slug (Str::slug), or $prefix and the id's
 * first 8 characters for a title that gives none (one in Dzongkha), with `-2`, `-3` added while another row of
 * $query (the current school's, by RLS) has it. The unique index is the backstop against a save in the same instant:
 * SavePost and SaveEvent refuse that in words.
 */
final class Slugs
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query  every row of the item's table
     */
    public static function free(Builder $query, string $title, string $prefix, string $id): string
    {
        $base = Str::slug($title);
        if ($base === '') {
            $base = $prefix.'-'.substr($id, 0, 8);
        }

        $slug = $base;
        for ($n = 2; (clone $query)->where('slug', $slug)->whereKeyNot($id)->exists(); $n++) {
            $slug = $base.'-'.$n;
        }

        return $slug;
    }
}
