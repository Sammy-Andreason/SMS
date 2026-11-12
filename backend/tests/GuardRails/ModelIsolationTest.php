<?php

declare(strict_types=1);

use App\Platform\Database\Classified;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\Models\FixtureChild;
use Tests\Fixtures\Models\FixtureNoRls;
use Tests\Fixtures\Models\FixtureParent;
use Tests\Fixtures\Models\UnscopedModel;
use Tests\Support\ActsInSchool;
use Tests\Support\ModelWalker;

/**
 * @param  class-string<Model>  $class
 * @return Factory<Model>
 */
function factoryOf(string $class): Factory
{
    $factory = (new ReflectionMethod($class, 'factory'))->invoke(null);

    return $factory instanceof Factory ? $factory : throw new LogicException("{$class} has no factory");
}

/**
 * Made inside a school: a tenant model's factory may create its tenant parents, which needs one.
 *
 * @param  class-string<Model>  $class
 */
function modelHasFactory(string $class): bool
{
    ActsInSchool::as(twoSchools()[0]);

    try {
        return factoryOf($class)->make() instanceof Model;
    } catch (Throwable) {
        return false;
    }
}

/** @param class-string<Model> $class */
function modelIsClassified(string $class): bool
{
    return (new ReflectionClass($class))->getAttributes(Classified::class) !== [];
}

/**
 * One row in school A is visible to A and (through Eloquent) invisible to B.
 *
 * @param  class-string<Model>  $class
 */
function eloquentHidesFromOtherSchool(string $class): bool
{
    [$a, $b] = twoSchools();
    ActsInSchool::as($a);
    factoryOf($class)->create();
    $seenByA = $class::query()->count();
    ActsInSchool::as($b);

    return $seenByA === 1 && $class::query()->count() === 0;
}

/**
 * The same, through raw SQL on the table: only row level security stands in the way.
 *
 * @param  class-string<Model>  $class
 */
function rawSqlHidesFromOtherSchool(string $class): bool
{
    [$a, $b] = twoSchools();
    $table = (new $class)->getTable();
    ActsInSchool::as($a);
    factoryOf($class)->create();
    $seenByA = DB::table($table)->count();
    ActsInSchool::as($b);

    return $seenByA === 1 && DB::table($table)->count() === 0;
}

/**
 * In school A, inserting a row stamped with school B's id must be refused by the database.
 *
 * @param  class-string<Model>  $class
 */
function rejectsForeignSchoolInsert(string $class): bool
{
    [$a, $b] = twoSchools();
    ActsInSchool::as($a);
    $made = factoryOf($class)->make(['school_id' => $b->id]);
    $row = [...($made instanceof Model ? $made->getAttributes() : []), 'id' => (string) Str::uuid7()];

    try {
        DB::transaction(fn () => DB::table((new $class)->getTable())->insert($row));
    } catch (QueryException $e) {
        return str_contains($e->getMessage(), 'row-level security');
    }

    return false;
}

/**
 * The tenant models that fail a check. Discovered at run time; empty until the first tenant model
 * arrives, which is why the fixture controls below prove each check can fail. (A Pest dataset would
 * error on the empty set.)
 *
 * @param  callable(class-string<Model>): bool  $passes
 * @return list<class-string<Model>>
 */
function tenantModelsFailing(callable $passes): array
{
    return array_values(array_filter(ModelWalker::tenantModels(), fn (string $class): bool => ! $passes($class)));
}

it('has a factory for every tenant model', function (): void {
    expect(tenantModelsFailing(modelHasFactory(...)))->toBe([]);
});

it('hides a model created in school A from school B through Eloquent', function (): void {
    expect(tenantModelsFailing(eloquentHidesFromOtherSchool(...)))->toBe([]);
});

it('hides it from school B through raw SQL on its table', function (): void {
    expect(tenantModelsFailing(rawSqlHidesFromOtherSchool(...)))->toBe([]);
});

it('rejects inserting it with school B\'s school_id while in school A', function (): void {
    expect(tenantModelsFailing(rejectsForeignSchoolInsert(...)))->toBe([]);
});

it('carries a Classified attribute', function (): void {
    expect(tenantModelsFailing(modelIsClassified(...)))->toBe([]);
});

it('finds no tenant-table model that is missing BelongsToSchool', function (): void {
    expect(ModelWalker::unscopedModels())->toBe([]);
});

it('catches the unscoped fixture model', function (): void {
    expect(ModelWalker::unscopedModels(ModelWalker::FIXTURES))->toBe([UnscopedModel::class]);
    expect(ModelWalker::tenantModels(ModelWalker::FIXTURES))->toContain(FixtureParent::class, FixtureChild::class, FixtureNoRls::class);
    expect(ModelWalker::tenantModels(ModelWalker::FIXTURES))->not->toContain(UnscopedModel::class);
});

it('passes a correctly built fixture model through every isolation check', function (): void {
    expect(modelHasFactory(FixtureParent::class))->toBeTrue();
    expect(modelIsClassified(FixtureParent::class))->toBeTrue();
    expect(eloquentHidesFromOtherSchool(FixtureParent::class))->toBeTrue();
    expect(rawSqlHidesFromOtherSchool(FixtureParent::class))->toBeTrue();
    expect(rejectsForeignSchoolInsert(FixtureParent::class))->toBeTrue();
});

it('fails the isolation checks for fixture models that break them', function (): void {
    // Canaries: no factory, no Classified, and a table without RLS.
    expect(modelHasFactory(FixtureChild::class))->toBeFalse();
    expect(modelIsClassified(FixtureChild::class))->toBeFalse();
    expect(eloquentHidesFromOtherSchool(FixtureNoRls::class))->toBeTrue();
    expect(rawSqlHidesFromOtherSchool(FixtureNoRls::class))->toBeFalse();
    expect(rejectsForeignSchoolInsert(FixtureNoRls::class))->toBeFalse();
});
