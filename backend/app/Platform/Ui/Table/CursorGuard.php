<?php

declare(strict_types=1);

namespace App\Platform\Ui\Table;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Str;
use Throwable;

/**
 * Accepts a client's cursor for a kit table only if its sort could have produced it. Each value must also be valid
 * input for its column's type (pg_input_is_valid, which reports instead of raising, and needs PostgreSQL 16 or
 * newer): a forged "not a date" on a date column would otherwise fail the query, and abort the request's
 * transaction.
 */
final class CursorGuard
{
    /**
     * Kept for the life of the process, with no flush: a column's type changes only in a migration, and a deploy
     * restarts the workers (php-fpm, queue, Octane) that would hold the old one.
     *
     * @var array<string, string|null> "table.column" => its type as format_type() names it (null: no such column)
     */
    private static array $types = [];

    /**
     * The decoded cursor, or null for the first page.
     *
     * @param  Builder<covariant Model>  $query
     * @param  array<string, array{string, string}>  $columns  each order's name => the table and column its value is, the key last
     */
    public static function accept(?string $encoded, Builder $query, array $columns): ?Cursor
    {
        if ($encoded === null || $encoded === '') {
            return null;
        }

        try {
            $cursor = Cursor::fromEncoded($encoded);
        } catch (Throwable) {
            return null;
        }

        if (! $cursor instanceof Cursor) {
            return null;
        }

        $parameters = $cursor->toArray();
        unset($parameters['_pointsToNextItems']);

        $names = array_keys($columns);
        $id = $parameters[end($names)] ?? null;

        // Postgres rejects a malformed uuid with an error, not an empty page.
        if (count($parameters) !== count($columns) || ! is_string($id) || ! Str::isUuid($id)) {
            return null;
        }

        foreach ($columns as $name => [$table, $column]) {
            $value = $parameters[$name] ?? null;

            if (! is_scalar($value) || ! self::validInputFor($query, $table, $column, is_bool($value) ? ($value ? 'true' : 'false') : (string) $value)) {
                return null;
            }
        }

        return $cursor;
    }

    /**
     * Whether $value is valid input for the type of $table's $column (false for a column it lacks).
     *
     * @param  Builder<covariant Model>  $query
     */
    private static function validInputFor(Builder $query, string $table, string $column, string $value): bool
    {
        $connection = $query->getConnection();
        $key = $table.'.'.$column;

        if (! array_key_exists($key, self::$types)) {
            $type = $connection->scalar(
                'select format_type(a.atttypid, a.atttypmod) from pg_attribute a '
                .'where a.attrelid = to_regclass(?) and a.attname = ? and a.attnum > 0 and not a.attisdropped',
                [$table, $column],
            );
            self::$types[$key] = is_string($type) ? $type : null;
        }

        if (self::$types[$key] === null) {
            return false;
        }

        return $connection->scalar('select pg_input_is_valid(?, ?)', [$value, self::$types[$key]]) === true;
    }
}
