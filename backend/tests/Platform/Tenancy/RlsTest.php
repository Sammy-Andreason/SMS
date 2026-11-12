<?php

declare(strict_types=1);

use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\Models\FixtureParent;

// These run as sms_app (the default connection): the real application role, subject to the policy.

/**
 * School B has one parent, school A has one parent, and A is left as the current school.
 *
 * @return array{0: School, 1: School, 2: FixtureParent, 3: CurrentSchool}
 */
function rlsFixture(): array
{
    $current = app(CurrentSchool::class);
    [$a, $b] = twoSchools();

    $current->set($b);
    FixtureParent::create(['name' => 'b1']);
    $current->set($a);
    $parentA = FixtureParent::create(['name' => 'a1']);

    return [$a, $b, $parentA, $current];
}

it('runs the suite as sms_app, which is not an owner, superuser or BYPASSRLS role', function (): void {
    $role = dbRow(
        'select r.rolname, r.rolsuper, r.rolbypassrls, (select count(*) from pg_class c where c.relowner = r.oid) as owned
         from pg_roles r where r.rolname = current_user'
    );

    expect($role['rolname'])->toBe('sms_app')
        ->and($role['rolsuper'])->toBeFalse()
        ->and($role['rolbypassrls'])->toBeFalse()
        ->and($role['owned'])->toBe(0);
});

it('hides another school\'s rows from raw SQL', function (): void {
    [$a] = rlsFixture();
    $rows = dbRows('select * from fixture_parents');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['school_id'])->toBe($a->id)
        ->and(FixtureParent::withoutGlobalScopes()->count())->toBe(1);
});

it('shows no rows to raw SQL when no school is set', function (): void {
    [, , , $current] = rlsFixture();
    $current->clear();

    expect(DB::select('select * from fixture_parents'))->toBeEmpty()
        ->and(FixtureParent::withoutGlobalScopes()->count())->toBe(0);
});

it('shows no rows to raw SQL when the setting was never defined on the session', function (): void {
    rlsFixture();
    // Not just '': a session on which set_config never ran has no value at all.
    DB::statement('reset app.school_id');

    expect(DB::select('select * from fixture_parents'))->toBeEmpty();
});

it('rejects an insert carrying another school\'s school_id', function (): void {
    [$a, $b] = rlsFixture();
    $insert = fn () => DB::transaction(fn () => DB::table('fixture_parents')->insert([
        'id' => (string) Str::uuid7(),
        'school_id' => $b->id,
        'name' => 'smuggled',
    ]));

    expect($insert)->toThrow(QueryException::class, 'row-level security');
});

it('rejects an insert when no school is set', function (): void {
    [$a, , , $current] = rlsFixture();
    $current->clear();

    $insert = fn () => DB::transaction(fn () => DB::table('fixture_parents')->insert([
        'id' => (string) Str::uuid7(),
        'school_id' => $a->id,
        'name' => 'nobody',
    ]));

    expect($insert)->toThrow(QueryException::class, 'row-level security');
});

it('rejects an update that moves a row to another school', function (): void {
    [$a, $b, $parentA] = rlsFixture();
    $move = fn () => DB::transaction(
        fn () => DB::table('fixture_parents')->where('id', $parentA->id)->update(['school_id' => $b->id])
    );

    expect($move)->toThrow(QueryException::class, 'row-level security');

    $parentA->refresh();
    expect($parentA->school_id)->toBe($a->id);
});

it('cannot update or delete another school\'s rows', function (): void {
    [$a, $b, , $current] = rlsFixture();
    $current->set($b);
    $bId = FixtureParent::query()->value('id');
    $current->set($a);

    expect(DB::table('fixture_parents')->where('id', $bId)->update(['name' => 'hijacked']))->toBe(0)
        ->and(DB::table('fixture_parents')->where('id', $bId)->delete())->toBe(0);

    $current->set($b);
    expect(FixtureParent::query()->value('name'))->toBe('b1');
});

it('sets FORCE ROW LEVEL SECURITY on tenant tables', function (): void {
    foreach (['fixture_parents', 'fixture_children'] as $table) {
        $flags = dbRow(
            'select relrowsecurity, relforcerowsecurity from pg_class where relname = ? and relnamespace = \'public\'::regnamespace',
            [$table]
        );

        expect($flags['relrowsecurity'])->toBeTrue("{$table} has RLS enabled")
            ->and($flags['relforcerowsecurity'])->toBeTrue("{$table} has RLS forced");
    }
});

it('creates the tenant_isolation policy for reads and writes', function (): void {
    $policy = dbRow(
        "select policyname, cmd, qual, with_check from pg_policies where tablename = 'fixture_parents' and policyname = 'tenant_isolation'"
    );
    $expected = "school_id = ( SELECT (NULLIF(current_setting('app.school_id'::text, true), ''::text))::uuid";

    expect($policy['policyname'])->toBe('tenant_isolation')
        ->and($policy['cmd'])->toBe('ALL')
        ->and($policy['qual'])->toContain($expected)
        ->and($policy['with_check'])->toContain($expected);
});
