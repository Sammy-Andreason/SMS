<?php

declare(strict_types=1);

namespace App\Modules\Website\Livewire;

/**
 * Up and Down on the website's ordered lists (an album's or event's photos, the gallery's albums): the list's ids with
 * one moved a place, for the Action that saves the whole order.
 */
final class OneStep
{
    /**
     * $ids with $id moved one place ($direction `up` or `down`), or null when it cannot move: not in the list, already
     * at that end, or another direction.
     *
     * @param  list<string>  $ids
     * @return list<string>|null
     */
    public static function move(array $ids, string $id, string $direction): ?array
    {
        $at = array_search($id, $ids, true);
        $to = match ($direction) {
            'up' => is_int($at) ? $at - 1 : -1,
            'down' => is_int($at) ? $at + 1 : -1,
            default => -1,
        };
        if (! is_int($at) || ! isset($ids[$to])) {
            return null;
        }
        [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];

        return array_values($ids);
    }
}
