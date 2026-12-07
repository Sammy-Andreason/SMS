<?php

declare(strict_types=1);

namespace App\Platform\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\PostgresGrammar;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Row triggers a module needs for itself (its `Queries/Schema` class, called from its migration on the migration's
 * connection), written the way BlueprintMacros writes its own: through triggerFor, a `create or replace` function
 * and a trigger of the same name, each refusal raised as `<name>: <message>` so Violation names it.
 */
final class Triggers
{
    /** Installs, or replaces, the row trigger $name on $table, fired $timing ("before insert"), running $body. */
    public static function install(string $table, string $name, string $timing, string $body): void
    {
        $connection = DB::connection();
        $grammar = $connection->getSchemaGrammar();

        if (! $grammar instanceof PostgresGrammar) {
            throw new LogicException('Triggers are written for PostgreSQL.');
        }

        foreach (BlueprintMacros::triggerFor($grammar, new Blueprint($connection, $table), $name, $timing, 'for each row', $body, replace: true) as $statement) {
            DB::statement($statement);
        }
    }

    /** Removes the trigger $name from $table (its function stays, as migrate:fresh leaves it). */
    public static function drop(string $table, string $name): void
    {
        DB::statement('drop trigger if exists '.DB::getQueryGrammar()->wrap($name).' on '.DB::getQueryGrammar()->wrapTable($table));
    }

    /**
     * A body that reads a parent row as the writer does (under RLS) and holds it FOR SHARE, then runs $checks on what
     * it read (as `parent.<column>`), so a row it waited for is checked as committed. A parent it cannot see (another
     * school's, or none) lets the row through to the foreign key and RLS, which refuse it with their own errors.
     *
     * @param  list<array{string, string}>  $checks
     */
    public static function lockedParentCheck(string $columns, string $from, string $where, array $checks): string
    {
        return "declare
                parent record;
            begin
                select {$columns} into parent from {$from} where {$where} for share;
                if not found then
                    return new;
                end if;
                ".self::checks($checks).'
                return new;
            end';
    }

    /** A statement that always raises $message (check_violation): for a branch that has already decided to refuse. */
    public static function raise(string $message): string
    {
        return BlueprintMacros::raiseFor($message, 'check_violation');
    }

    /**
     * Each [condition, message] as `if <condition> then raise <message> (check_violation)`. A message starts with
     * the name Violation reports, and carries no value.
     *
     * @param  list<array{string, string}>  $checks
     */
    public static function checks(array $checks): string
    {
        return implode("\n", array_map(
            fn (array $check): string => "if {$check[0]} then\n".BlueprintMacros::raiseFor($check[1], 'check_violation')."\nend if;",
            $checks,
        ));
    }
}
