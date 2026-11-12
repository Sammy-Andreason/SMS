<?php

declare(strict_types=1);

use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\MissingSchoolContext;
use Tests\Fixtures\Models\FixtureParent;

it('only returns rows of the current school', function (): void {
    $current = app(CurrentSchool::class);
    [$a, $b] = twoSchools();

    $current->set($a);
    FixtureParent::create(['name' => 'a1']);
    FixtureParent::create(['name' => 'a2']);
    $current->set($b);
    FixtureParent::create(['name' => 'b1']);

    expect(FixtureParent::query()->pluck('name')->all())->toBe(['b1']);

    $current->set($a);

    expect(FixtureParent::query()->count())->toBe(2)
        ->and(FixtureParent::query()->toRawSql())->toContain('"fixture_parents"."school_id" = \''.$a->id.'\'');
});

it('returns nothing when no school is set', function (): void {
    $current = app(CurrentSchool::class);
    [$a] = twoSchools();
    $current->set($a);
    FixtureParent::create(['name' => 'a1']);
    $current->clear();

    expect(FixtureParent::query()->count())->toBe(0)
        ->and(FixtureParent::query()->toSql())->toContain('1 = 0');
});

it('fills school_id on create from context', function (): void {
    [$a] = twoSchools();
    app(CurrentSchool::class)->set($a);

    $parent = FixtureParent::create(['name' => 'a1']);

    expect($parent->school_id)->toBe($a->id)
        ->and($parent->school?->is($a))->toBeTrue()
        ->and($parent->id)->toBeUuid();
});

it('throws MissingSchoolContext when creating without context', function (): void {
    expect(fn () => FixtureParent::create(['name' => 'orphan']))->toThrow(MissingSchoolContext::class);
});
