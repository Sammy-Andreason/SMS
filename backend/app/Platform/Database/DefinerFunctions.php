<?php

declare(strict_types=1);

namespace App\Platform\Database;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * The only way to create a cross-school read (ARCHITECTURE 2.2, 2.4).
 *
 * Each function is `SECURITY DEFINER`, owned by `sms_definer` (NOLOGIN, NOBYPASSRLS,
 * read-only through a `definer_lookup` policy on an allow-listed table), has a pinned
 * search_path, and is executable by `sms_app` only. Used in migrations, which run as
 * `sms_owner`; the order matters: ACL changes first, then the owner change.
 *
 * Names starting `fixture_` are accepted in the testing environment only, so the
 * mechanism can be proved without adding a sixth real function.
 */
final class DefinerFunctions
{
    public const array ALLOWED = [
        'identity_contact_known',
        'identity_matches_for_contact',
        'identity_schools_for_user',
        'support_grants_active',
        'owner_usage_counts',
    ];

    /** Tables that may carry a `definer_lookup` policy: what the five functions read (sms_usage_monthly: fees A6). */
    public const array LOOKUP_TABLES = ['staff', 'guardians', 'students', 'school_logins', 'support_grants', 'sms_usage_monthly'];

    /**
     * Creates the function, replacing every existing overload of that name: a changed signature must not leave
     * the old version callable.
     *
     * @param  string  $signature  argument list, e.g. `p_type text, p_value text` (may be empty)
     * @param  string  $returns  what follows RETURNS, e.g. `boolean` or `TABLE (school_id uuid)`
     * @param  string  $sqlBody  the SQL body (a single statement or query)
     */
    public static function create(string $name, string $signature, string $returns, string $sqlBody): void
    {
        self::assertFunctionAllowed($name);
        self::assertShape($signature, $returns);

        if (str_contains($sqlBody, '$definer$')) {
            throw new InvalidArgumentException('A definer function body cannot contain the $definer$ quote tag.');
        }

        // migrate:fresh drops tables but not functions, and sms_owner cannot replace one that sms_definer owns.
        self::drop($name);

        self::run("create function public.{$name}({$signature}) returns {$returns} "
            .'language sql stable security definer set search_path = public, pg_temp '
            ."as \$definer\$ {$sqlBody} \$definer\$");
        self::run("revoke all on function public.{$name}({$signature}) from public");
        self::run("grant execute on function public.{$name}({$signature}) to sms_app");
        // Last: after the owner changes, sms_owner can no longer alter the ACL.
        self::run("alter function public.{$name}({$signature}) owner to sms_definer");
    }

    /** Drops every overload of the function (there is at most one, unless a signature changed). */
    public static function drop(string $name): void
    {
        self::assertFunctionAllowed($name);

        $overloads = DB::select(
            "select p.oid::regprocedure::text as signature from pg_proc p join pg_namespace n on n.oid = p.pronamespace
             where n.nspname = 'public' and p.proname = ? order by 1",
            [$name],
        );

        foreach ($overloads as $overload) {
            $signature = is_object($overload) ? ($overload->signature ?? null) : null;

            if (is_string($signature)) {
                // Only the owner may drop it, and sms_owner holds sms_definer with SET but not INHERIT.
                self::asDefiner("drop function public.{$signature}");
            }
        }
    }

    /** Let the definer functions read this table, regardless of the current school. Safe to run twice. */
    public static function allowLookup(string $table): void
    {
        self::assertLookupAllowed($table);

        self::run("grant select on table public.{$table} to sms_definer");
        self::run("drop policy if exists definer_lookup on public.{$table}");
        self::run("create policy definer_lookup on public.{$table} for select to sms_definer using (true)");
    }

    /** The inverse of allowLookup, for a migration's down() or a table that leaves the allow-list. Safe to run twice. */
    public static function disallowLookup(string $table): void
    {
        self::assertLookupAllowed($table);

        self::run("drop policy if exists definer_lookup on public.{$table}");
        self::run("revoke select on table public.{$table} from sms_definer");
    }

    /**
     * A signature is a list of `name type` pairs and a return type is a type name or `table (name type, ...)`:
     * letters, digits, underscores, spaces and `[]` only. Anything else (a quote, a semicolon, a default
     * expression, an extra clause) is refused before it can reach the DDL.
     */
    public static function assertShape(string $signature, string $returns): void
    {
        $type = '[a-z][a-z0-9_]*(?: [a-z][a-z0-9_]*)*(?:\[\])?';
        $columns = "[a-z_][a-z0-9_]* {$type}(?:, [a-z_][a-z0-9_]* {$type})*";

        if ($signature !== '' && preg_match("/^{$columns}$/i", $signature) !== 1) {
            throw new InvalidArgumentException("[{$signature}] is not a plain list of argument names and types.");
        }

        // A type may be several words (`timestamp with time zone`), so a plain return type could smuggle in a
        // function option (`integer security invoker`); options are refused there. The table form needs no such
        // check: it is anchored from `table (` to `)`, and its column names may be any word.
        $options = '/\b(language|security|set|as|stable|volatile|immutable|strict|cost|rows|parallel|leakproof|window|returns)\b/i';
        $plain = preg_match("/^{$type}$/i", $returns) === 1 && preg_match($options, $returns) !== 1;
        $table = preg_match("/^table \\({$columns}\\)$/i", $returns) === 1;

        if (! $plain && ! $table) {
            throw new InvalidArgumentException("[{$returns}] is not a plain return type.");
        }
    }

    /** Runs one statement as sms_definer and always goes back to the session role. */
    private static function asDefiner(string $sql): void
    {
        self::run('set role sms_definer');

        try {
            self::run($sql);
        } catch (Throwable $e) {
            // Inside an aborted transaction even `reset role` fails; that must not hide the real error.
            try {
                self::run('reset role');
            } catch (Throwable) {
                // The transaction is being rolled back, which also restores the role.
            }

            throw $e;
        }

        self::run('reset role');
    }

    /** Identifiers and bodies come from migrations and allow-lists, never from user input. */
    private static function run(string $sql): void
    {
        // Larastan wants a literal-string here; DDL for a function name cannot be a bound parameter.
        DB::unprepared($sql); // @phpstan-ignore argument.type
    }

    private static function assertFunctionAllowed(string $name): void
    {
        if (! in_array($name, self::ALLOWED, true) && ! self::isFixture($name)) {
            throw new InvalidArgumentException("[{$name}] is not one of the allowed SECURITY DEFINER functions.");
        }
    }

    private static function assertLookupAllowed(string $table): void
    {
        if (! in_array($table, self::LOOKUP_TABLES, true) && ! self::isFixture($table)) {
            throw new InvalidArgumentException("[{$table}] is not on the definer lookup allow-list.");
        }
    }

    private static function isFixture(string $name): bool
    {
        return preg_match('/^fixture_[a-z0-9_]+$/', $name) === 1 && app()->environment('testing');
    }
}
