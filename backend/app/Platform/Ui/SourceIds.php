<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Database\IdChunks;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;

/**
 * What a module's SourceLink reads of many source documents at once (phase F cleanup 3): of the ids asked about, those
 * its query finds, in chunks of ids (IdChunks), each with a column of its own.
 */
final class SourceIds
{
    /**
     * Of $ids (one that is not a UUID is never a document), the rows of $model found by key, each with its $column (its
     * own id when null), by id, in the order found.
     *
     * @param  class-string<Model>  $model
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public static function pluck(string $model, array $ids, ?string $column = null): array
    {
        $key = (new $model)->getKeyName();
        $found = [];
        foreach (IdChunks::of(array_values(array_filter($ids, Str::isUuid(...)))) as $chunk) {
            foreach ($model::query()->whereKey($chunk)->pluck($column ?? $key, $key) as $id => $value) {
                $found[(string) $id] = is_string($value) ? $value : throw new LogicException('A source document came back without its '.($column ?? $key).'.');
            }
        }

        return $found;
    }
}
