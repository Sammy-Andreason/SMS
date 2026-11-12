<?php

declare(strict_types=1);

namespace App\Platform\Database;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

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

    /** Tables that may carry a `definer_lookup` policy. Task 15 adds what `owner_usage_counts` reads. */
    public const array LOOKUP_TABLES = ['staff', 'guardians', 'students', 'school_logins', 'support_grants'];

    /**
     * @param  string  $signature  argument list, e.g. `p_type text, p_value text` (may be empty)
     * @param  string  $returns  what follows RETURNS, e.g. `boolean` or `TABLE (school_id uuid)`
     * @param  string  $sqlBody  the SQL body (a single statement or query)
     */
    public static function create(string $name, string $signature, string $returns, string $sqlBody): void
    {
        self::assertFunctionAllowed($name);

        if (str_contains($sqlBody, '$definer$')) {
            throw new InvalidArgumentException('A definer function body cannot contain the $definer$ quote tag.');
        }

        // migrate:fresh drops tables but not functions, and sms_owner cannot replace one that sms_definer owns.
        self::drop($name, $signature);

        self::run("create function public.{$name}({$signature}) returns {$returns} "
            .'language sql stable security definer set search_path = public, pg_temp '
            ."as \$definer\$ {$sqlBody} \$definer\$");
        self::run("revoke all on function public.{$name}({$signature}) from public");
        self::run("grant execute on function public.{$name}({$signature}) to sms_app");
        // Last: after the owner changes, sms_owner can no longer alter the ACL.
        self::run("alter function public.{$name}({$signature}) owner to sms_definer");
    }

    public static function drop(string $name, string $signature): void
    {
        self::assertFunctionAllowed($name);

        // Only the owner may drop it, and sms_owner holds sms_definer with SET but not INHERIT.
        self::run('set role sms_definer');

        try {
            self::run("drop function if exists public.{$name}({$signature})");
        } finally {
            self::run('reset role');
        }
    }

    /** Let the definer functions read this table, regardless of the current school. */
    public static function allowLookup(string $table): void
    {
        if (! in_array($table, self::LOOKUP_TABLES, true) && ! self::isFixture($table)) {
            throw new InvalidArgumentException("[{$table}] is not on the definer lookup allow-list.");
        }

        self::run("grant select on table public.{$table} to sms_definer");
        self::run("create policy definer_lookup on public.{$table} for select to sms_definer using (true)");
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

    private static function isFixture(string $name): bool
    {
        return preg_match('/^fixture_[a-z0-9_]+$/', $name) === 1 && app()->environment('testing');
    }
}
