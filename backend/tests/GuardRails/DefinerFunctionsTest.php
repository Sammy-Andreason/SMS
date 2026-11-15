<?php

declare(strict_types=1);

use App\Platform\Database\DefinerFunctions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Commit two schools with one fixture_parents row each through the owner connection,
 * run the callback, then remove them. Committed (not inside the test wrapper) because
 * the owner connection is a different session from the wrapped sms_app one.
 *
 * @param  callable(string, string): void  $callback  receives the two school ids
 */
function withCommittedFixtureRows(callable $callback): void
{
    $owner = DB::connection('pgsql_owner');
    $ids = [(string) Str::uuid7(), (string) Str::uuid7()];

    try {
        foreach ($ids as $i => $id) {
            $owner->table('schools')->insert([
                'id' => $id, 'name' => "Definer {$i}", 'slug' => "definer-{$i}-".Str::lower(Str::random(6)),
                'timezone' => 'Asia/Thimphu', 'currency' => 'BTN', 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $owner->select("select set_config('app.school_id', ?, false)", [$id]);
            $owner->table('fixture_parents')->insert([
                'id' => (string) Str::uuid7(), 'school_id' => $id, 'name' => "row {$i}",
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $owner->select("select set_config('app.school_id', '', false)");

        $callback($ids[0], $ids[1]);
    } finally {
        foreach ($ids as $id) {
            $owner->select("select set_config('app.school_id', ?, false)", [$id]);
            $owner->table('fixture_parents')->where('school_id', $id)->delete();
        }
        $owner->select("select set_config('app.school_id', '', false)");
        $owner->table('schools')->whereIn('id', $ids)->delete();
    }
}

it('allows only the five named SECURITY DEFINER functions', function () {
    $names = collect(DB::select("select proname from pg_proc p join pg_namespace n on n.oid = p.pronamespace where n.nspname = 'public' and prosecdef and proname not like 'fixture\\_%'"))
        ->pluck('proname');

    expect($names->diff(DefinerFunctions::ALLOWED))->toBeEmpty();
    expect(DefinerFunctions::ALLOWED)->toHaveCount(5);
    // What the five read: the identity tables, support grants, and the SMS meter (fees A6).
    expect(DefinerFunctions::LOOKUP_TABLES)->toBe(['staff', 'guardians', 'students', 'school_logins', 'support_grants', 'sms_usage_monthly']);
});

it('has exactly the five allowed definer functions now', function () {
    // Set equality, not a subset: each of the five exists, owned by sms_definer, and nothing else does.
    $names = dbStrings("select proname::text from pg_proc p join pg_namespace n on n.oid = p.pronamespace where n.nspname = 'public' and prosecdef and proname not like 'fixture\\_%'");
    $allowed = DefinerFunctions::ALLOWED;
    sort($names);
    sort($allowed);

    expect($names)->toBe($allowed);
});

it('lets sms_definer read exactly the users columns owner_usage_counts needs', function () {
    // Every column of users, asked one by one: the full set sms_definer may read is pinned.
    // From the catalogue itself (pg_attribute), not information_schema, which shows only columns the asking role may see.
    $readable = dbStrings("select attname::text from pg_attribute where attrelid = 'public.users'::regclass and attnum > 0 and not attisdropped
        and has_column_privilege('sms_definer', 'public.users', attname, 'select') order by 1");

    expect($readable)->toBe(['id', 'last_login_at'])
        ->and(dbRow("select has_table_privilege('sms_definer', 'users', 'select') as ok")['ok'])->toBeFalse();
});

it('gives the owner functions counts and grant times only', function () {
    $columns = fn (string $function): array => dbStrings('select unnest(proargnames)::text from pg_proc where proname = ? and prosecdef', [$function]);

    expect($columns('owner_usage_counts'))->toBe(['school_id', 'students', 'staff', 'active_users', 'sms_sent'])
        ->and($columns('support_grants_active'))->toBe(['school_id', 'expires_at']);
});

it('accepts the changed owner_usage_counts signature and still has exactly five functions', function () {
    // One overload only: recreating it with sms_sent dropped the four-column version.
    expect(overloadsOf('owner_usage_counts'))->toBe(['owner_usage_counts()'])
        ->and(dbStrings("select pg_get_function_result('owner_usage_counts'::regproc)"))
        ->toBe(['TABLE(school_id uuid, students bigint, staff bigint, active_users bigint, sms_sent bigint)'])
        ->and(dbStrings("select proname::text from pg_proc p join pg_namespace n on n.oid = p.pronamespace where n.nspname = 'public' and prosecdef and proname not like 'fixture\\_%'"))
        ->toHaveCount(5)
        ->and(DefinerFunctions::ALLOWED)->toHaveCount(5);

    // The meter it reads carries the definer_lookup policy, and the function sees every school's month through it.
    expect(dbStrings("select policyname::text from pg_policies where tablename = 'sms_usage_monthly' order by 1"))->toBe(['definer_lookup', 'tenant_isolation']);
});

it('refuses to create a function or lookup outside the allow-lists', function () {
    expect(fn () => DefinerFunctions::create('sneaky_reader', '', 'integer', 'select 1'))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => DefinerFunctions::allowLookup('users'))
        ->toThrow(InvalidArgumentException::class);
});

it('pins search_path and revokes PUBLIC execute on every definer function', function () {
    $functions = dbRows("select proname, pg_get_userbyid(proowner) as owner, proconfig, proacl is null as default_acl,
            coalesce((select bool_or(a.grantee = 0) from aclexplode(proacl) a), false) as public_execute,
            coalesce((select array_agg(pg_get_userbyid(a.grantee)) from aclexplode(proacl) a where a.privilege_type = 'EXECUTE' and a.grantee <> proowner), '{}') as grantees
        from pg_proc p join pg_namespace n on n.oid = p.pronamespace where n.nspname = 'public' and prosecdef");

    expect($functions)->not->toBeEmpty(); // the fixture function at least

    foreach ($functions as $function) {
        expect($function['owner'])->toBe('sms_definer')
            ->and($function['default_acl'])->toBeFalse()
            ->and($function['public_execute'])->toBeFalse()
            ->and($function['grantees'])->toBe('{sms_app}')
            ->and($function['proconfig'])->toBe('{"search_path=public, pg_temp"}');
    }
});

it('limits definer_lookup policies to allow-listed tables, read-only, for sms_definer', function () {
    $policies = dbRows("select tablename, cmd, roles::text as roles from pg_policies where policyname = 'definer_lookup' and tablename not like 'fixture\\_bad\\_%'");  // the schema canaries break this on purpose

    expect($policies)->not->toBeEmpty();

    foreach ($policies as $policy) {
        expect($policy['cmd'])->toBe('SELECT')
            ->and($policy['roles'])->toBe('{sms_definer}');

        $table = is_string($policy['tablename']) ? $policy['tablename'] : '';

        if (! str_starts_with($table, 'fixture_')) {
            expect(DefinerFunctions::LOOKUP_TABLES)->toContain($table);
        }
    }
});

it('makes sms_definer unable to log in or bypass RLS, and unreachable for sms_app', function () {
    $role = dbRow("select rolcanlogin, rolbypassrls, rolsuper from pg_roles where rolname = 'sms_definer'");
    expect($role)->toMatchArray(['rolcanlogin' => false, 'rolbypassrls' => false, 'rolsuper' => false]);

    expect(dbRow("select pg_has_role('sms_app', 'sms_definer', 'member') as m")['m'])->toBeFalse();
    expect(dbRow("select pg_has_role('sms_app', 'sms_definer', 'usage') as m")['m'])->toBeFalse();

    expect(fn () => DB::transaction(fn () => DB::statement('set role sms_definer')))
        ->toThrow(QueryException::class);

    // sms_owner is a member to hand over ownership, but does not inherit the role's privileges.
    $membership = dbRow("select inherit_option, set_option from pg_auth_members where roleid = 'sms_definer'::regrole and member = 'sms_owner'::regrole");
    expect($membership)->toMatchArray(['inherit_option' => false, 'set_option' => true]);
});

it('lets sms_app with no school read every school through a definer function, and nothing directly', function () {
    withCommittedFixtureRows(function (string $a, string $b) {
        expect(dbSchoolSetting())->toBe('');

        expect(DB::scalar('select count(*) from fixture_parents'))->toBe(0);

        $viaFunction = dbRows('select school_id, name from fixture_all_parents()');
        expect(collect($viaFunction)->pluck('school_id')->sort()->values()->all())->toBe(collect([$a, $b])->sort()->values()->all());

        // The function does not open the table: still nothing directly, and no writes through it.
        expect(DB::scalar('select count(*) from fixture_parents'))->toBe(0);
    });
});

it('keeps the table owner filtered when reading directly with no school', function () {
    withCommittedFixtureRows(function () {
        $owner = DB::connection('pgsql_owner');
        expect($owner->scalar("select coalesce(current_setting('app.school_id', true), '')"))->toBe('');
        expect($owner->table('fixture_parents')->count())->toBe(0);
    });
});

it('lets sms_definer read only the schools columns the definer functions need', function () {
    // Every column of schools, asked one by one (as for users): id and is_active for the identity and support
    // functions, timezone for owner_usage_counts' "this month" (sms_sent).
    $readable = dbStrings("select attname::text from pg_attribute where attrelid = 'public.schools'::regclass and attnum > 0 and not attisdropped
        and has_column_privilege('sms_definer', 'public.schools', attname, 'select') order by 1");

    expect($readable)->toBe(['id', 'is_active', 'timezone']);
    expect(dbRow("select has_table_privilege('sms_definer', 'schools', 'select') as ok")['ok'])->toBeFalse();
    expect(dbRow("select has_table_privilege('sms_definer', 'users', 'select') as ok")['ok'])->toBeFalse();
});

it('creates the three identity functions owned by sms_definer', function () {
    expect(dbStrings("select proname::text from pg_proc p join pg_namespace n on n.oid = p.pronamespace where n.nspname = 'public' and prosecdef and pg_get_userbyid(proowner) = 'sms_definer' and proname like 'identity\\_%' order by proname"))
        ->toBe(['identity_contact_known', 'identity_matches_for_contact', 'identity_schools_for_user']);
});

it('keeps student emergency contacts out of every identity lookup', function () {
    // Their phones are whom to call, never a sign-in contact (ARCHITECTURE 3.15): not on the lookup allow-list,
    // no definer_lookup policy, and no SECURITY DEFINER function reads the table.
    expect(DefinerFunctions::LOOKUP_TABLES)->not->toContain('student_emergency_contacts')
        ->and(dbStrings("select policyname::text from pg_policies where tablename = 'student_emergency_contacts' order by 1"))->toBe(['tenant_isolation'])
        ->and(dbStrings("select proname::text from pg_proc p join pg_namespace n on n.oid = p.pronamespace where n.nspname = 'public' and prosecdef and prosrc ilike '%emergency%'"))->toBe([])
        // The functions are there to search (the check above would pass on none).
        ->and(dbStrings("select proname::text from pg_proc p join pg_namespace n on n.oid = p.pronamespace where n.nspname = 'public' and prosecdef and prosrc ilike '%guardians%'"))->not->toBeEmpty();
});

/**
 * Runs the callback with DefinerFunctions working on the owner connection, as it does in a migration. What it
 * creates is really committed (the owner connection is outside the test's transaction), so callers clean up.
 */
function asMigration(callable $callback): void
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_owner');

    try {
        $callback();
    } finally {
        DB::setDefaultConnection($default);
    }
}

/** @return list<string> */
function overloadsOf(string $function): array
{
    return dbStrings("select p.oid::regprocedure::text from pg_proc p join pg_namespace n on n.oid = p.pronamespace where n.nspname = 'public' and p.proname = ? order by 1", [$function]);
}

it('replaces every overload when a function is created again with another signature', function () {
    asMigration(function (): void {
        try {
            DefinerFunctions::create('fixture_overloaded', 'p_a integer', 'integer', 'select p_a');
            DefinerFunctions::create('fixture_overloaded', 'p_a text, p_b text', 'text', 'select p_a || p_b');

            // The old one-argument version must not stay callable beside the new one.
            expect(overloadsOf('fixture_overloaded'))->toBe(['fixture_overloaded(text,text)']);
        } finally {
            DefinerFunctions::drop('fixture_overloaded');
        }

        expect(overloadsOf('fixture_overloaded'))->toBe([]);
    });
});

it('can allow a lookup twice, and take it away again', function () {
    asMigration(function (): void {
        $policies = fn (): array => dbStrings("select policyname from pg_policies where tablename = 'fixture_lookup_probe' order by 1");
        $mayRead = fn (): bool => DB::scalar("select has_table_privilege('sms_definer', 'public.fixture_lookup_probe', 'SELECT')") === true;

        DB::statement('create table fixture_lookup_probe (id uuid primary key)');

        try {
            DefinerFunctions::allowLookup('fixture_lookup_probe');
            DefinerFunctions::allowLookup('fixture_lookup_probe');
            expect($policies())->toBe(['definer_lookup'])->and($mayRead())->toBeTrue();

            DefinerFunctions::disallowLookup('fixture_lookup_probe');
            DefinerFunctions::disallowLookup('fixture_lookup_probe');
            expect($policies())->toBe([])->and($mayRead())->toBeFalse();
        } finally {
            DB::statement('drop table fixture_lookup_probe');
        }
    });
});

it('refuses a signature or return type that is more than a list of names and types', function (string $signature, string $returns) {
    expect(fn () => DefinerFunctions::create('fixture_shape', $signature, $returns, 'select 1'))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'statement in the signature' => ['p_a integer); drop table schools; --', 'integer'],
    'default expression' => ['p_a integer default (select 1)', 'integer'],
    'quote in the signature' => ["p_a text default 'x'", 'integer'],
    'statement in the return type' => ['p_a integer', 'integer language sql as $$ select 1 $$; --'],
    'security option smuggled into the return type' => ['', 'integer security invoker'],
    'unbalanced table' => ['', 'table (a uuid'],
]);

it('accepts the signatures and return types the real functions use', function (string $signature, string $returns) {
    DefinerFunctions::assertShape($signature, $returns);
    expect(true)->toBeTrue();
})->with([
    ['', 'boolean'],
    ['p_type text, p_value text', 'boolean'],
    ['p_user_id uuid', 'table (school_id uuid, subject_kind text)'],
    ['', 'table (school_id uuid, name text)'],
    ['p_ids uuid[], p_since timestamp with time zone', 'TABLE (school_id uuid, total bigint)'],
    // Column names may be words that are function options elsewhere.
    ['', 'table (school_id uuid, rows bigint, cost bigint, language text)'],
]);
