<?php

declare(strict_types=1);

namespace App\Platform\Database;

/**
 * Ids cut into chunks for a `whereIn` (F3a fix round 1): PostgreSQL refuses a statement of more than 65,535 bound
 * parameters, so a read over a list of ids that grows with a school's history takes them SIZE at a time (or the
 * `database.id_chunk_size` config, which a test lowers to walk the chunks with a few rows; F3a re-review minor).
 */
final class IdChunks
{
    public const int SIZE = 5000;

    /**
     * $ids, without repeats, in chunks of at most SIZE (or the config's size).
     *
     * @param  list<string>  $ids
     * @return list<non-empty-list<string>>
     */
    public static function of(array $ids): array
    {
        return array_chunk(array_values(array_unique($ids)), max(1, config()->integer('database.id_chunk_size', self::SIZE)));
    }
}
