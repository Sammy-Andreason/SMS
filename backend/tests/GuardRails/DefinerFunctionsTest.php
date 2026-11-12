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
    expect(DefinerFunctions::LOOKUP_TABLES)->toHaveCount(5);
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

it('lets sms_definer read only the schools columns the identity functions need', function () {
    $can = fn (string $column): bool => dbRow("select has_column_privilege('sms_definer', 'schools', ?, 'select') as ok", [$column])['ok'] === true;

    expect($can('id'))->toBeTrue()
        ->and($can('is_active'))->toBeTrue()
        ->and($can('name'))->toBeFalse()
        ->and($can('slug'))->toBeFalse();
    expect(dbRow("select has_table_privilege('sms_definer', 'schools', 'select') as ok")['ok'])->toBeFalse();
    expect(dbRow("select has_table_privilege('sms_definer', 'users', 'select') as ok")['ok'])->toBeFalse();
});

it('creates the three identity functions owned by sms_definer', function () {
    expect(dbStrings("select proname::text from pg_proc p join pg_namespace n on n.oid = p.pronamespace where n.nspname = 'public' and prosecdef and pg_get_userbyid(proowner) = 'sms_definer' and proname like 'identity\\_%' order by proname"))
        ->toBe(['identity_contact_known', 'identity_matches_for_contact', 'identity_schools_for_user']);
});
