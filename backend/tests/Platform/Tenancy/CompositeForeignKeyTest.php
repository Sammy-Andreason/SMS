<?php

declare(strict_types=1);

use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\Models\FixtureChild;
use Tests\Fixtures\Models\FixtureParent;

it('rejects a child in school A pointing at a parent in school B', function (): void {
    $current = app(CurrentSchool::class);
    [$a, $b] = twoSchools();
    $current->set($b);
    $parentB = FixtureParent::create(['name' => 'b parent']);
    $current->set($a);

    // The row passes RLS (school_id is A); only the composite FK can stop it. Postgres
    // runs foreign key checks without row-level security, so it sees B's parent and
    // fails on the school_id mismatch, which is a foreign key violation (23503).
    $insert = fn () => DB::transaction(fn () => DB::table('fixture_children')->insert([
        'id' => (string) Str::uuid7(),
        'school_id' => $a->id,
        'parent_id' => $parentB->id,
        'name' => 'cross-school',
    ]));

    expect($insert)->toThrow(QueryException::class, 'violates foreign key constraint');

    try {
        $insert();
    } catch (QueryException $e) {
        expect($e->getPrevious()?->getCode())->toBe('23503');
    }
});

it('accepts a child pointing at a parent in its own school', function (): void {
    $current = app(CurrentSchool::class);
    [$a] = twoSchools();
    $current->set($a);
    $parent = FixtureParent::create(['name' => 'a parent']);

    $child = FixtureChild::create(['parent_id' => $parent->id, 'name' => 'a child']);

    expect($child->parent?->is($parent))->toBeTrue()
        ->and(FixtureChild::query()->count())->toBe(1);
});

it('allows a nullable tenantForeign to be empty', function (): void {
    $current = app(CurrentSchool::class);
    [$a] = twoSchools();
    $current->set($a);

    $child = FixtureChild::create(['name' => 'orphan']);

    expect($child->parent_id)->toBeNull();
});

it('builds the tenant() key, index and RESTRICT foreign key', function (): void {
    $defs = implode("\n", dbStrings("select indexdef from pg_indexes where tablename = 'fixture_parents'"));

    expect($defs)->toContain('UNIQUE INDEX fixture_parents_school_id_id_unique ON public.fixture_parents USING btree (school_id, id)')
        ->and($defs)->toContain('fixture_parents_school_id_index ON public.fixture_parents USING btree (school_id)');

    $actions = dbStrings(
        "select confdeltype::text from pg_constraint where contype = 'f' and conrelid in ('fixture_parents'::regclass, 'fixture_children'::regclass)"
    );

    // fixture_parents -> schools, fixture_children -> schools, fixture_children -> fixture_parents
    expect($actions)->toBe(['r', 'r', 'r']);

    $childDefs = implode("\n", dbStrings("select indexdef from pg_indexes where tablename = 'fixture_children'"));
    expect($childDefs)->toContain('USING btree (school_id, parent_id)');

    $fk = dbStrings("select pg_get_constraintdef(oid) from pg_constraint where contype = 'f' and conrelid = 'fixture_children'::regclass");
    expect(implode("\n", $fk))->toContain('FOREIGN KEY (school_id, parent_id) REFERENCES fixture_parents(school_id, id) ON DELETE RESTRICT');
});

it('refuses to delete a parent that still has children', function (): void {
    $current = app(CurrentSchool::class);
    [$a] = twoSchools();
    $current->set($a);
    $parent = FixtureParent::create(['name' => 'a parent']);
    FixtureChild::create(['parent_id' => $parent->id, 'name' => 'a child']);

    expect(fn () => DB::transaction(fn () => $parent->delete()))
        ->toThrow(QueryException::class, 'violates foreign key constraint');
});
