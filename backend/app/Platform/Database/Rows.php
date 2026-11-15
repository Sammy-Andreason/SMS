<?php

declare(strict_types=1);

namespace App\Platform\Database;

/** Typed reads of the plain rows raw queries return (DB::select, DB::selectOne). */
final class Rows
{
    /** The column as an int: 0 when the row or the column is missing, or not numeric. */
    public static function int(mixed $row, string $column): int
    {
        $value = is_object($row) ? ($row->{$column} ?? 0) : 0;

        return is_numeric($value) ? (int) $value : 0;
    }
}
