<?php

declare(strict_types=1);

namespace App\Platform\Database;

/**
 * Ids cut into chunks for a `whereIn` (F3a fix round 1): PostgreSQL refuses a statement of more than 65,535 bound
 * parameters, so a read over a list of ids that grows with a school's history takes them SIZE at a time. Tests lower
 * $size to walk the chunks with a few rows, and put it back.
 */
final class IdChunks
{
    public const int SIZE = 5000;

    public static int $size = self::SIZE;

    /**
     * $ids, without repeats, in chunks of at most $size.
     *
     * @param  list<string>  $ids
     * @return list<non-empty-list<string>>
     */
    public static function of(array $ids): array
    {
        return array_chunk(array_values(array_unique($ids)), max(1, self::$size));
    }
}
