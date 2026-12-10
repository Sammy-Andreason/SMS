<?php

declare(strict_types=1);

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Modules\People\Models\Student;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\BuiltInRoles;
use App\Platform\Database\Classified;
use App\Platform\Database\GlobalTables;
use App\Platform\Database\SchemaInspector;
use App\Platform\Identity\Models\SchoolLogin;
use App\Platform\Tenancy\Models\School;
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
 * Two schools made quietly, without the built-in roles every new school is given (BuiltInRoles), so a count in
 * either sees only the row the check wrote. The checks are unchanged: one row in A, none in B.
 *
 * @return array{School, School}
 */
function isolationSchools(): array
{
    return [School::factory()->createQuietly(), School::factory()->createQuietly()];
}

/**
 * One row in school A is visible to A and (through Eloquent) invisible to B.
 *
 * @param  class-string<Model>  $class
 */
function eloquentHidesFromOtherSchool(string $class): bool
{
    [$a, $b] = isolationSchools();
    ActsInSchool::as($a);
    seedRolesFor($class);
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
    return tableHidesFromOtherSchool((new $class)->getTable(), function () use ($class): void {
        seedRolesFor($class);
        factoryOf($class)->create();
    });
}

/**
 * In school A, inserting a row stamped with school B's id must be refused by the database.
 *
 * @param  class-string<Model>  $class
 */
function rejectsForeignSchoolInsert(string $class): bool
{
    return tableRejectsForeignSchoolInsert((new $class)->getTable(), function (School $b) use ($class): array {
        seedRolesFor($class);
        $made = factoryOf($class)->make(['school_id' => $b->id]);

        return $made instanceof Model ? $made->getAttributes() : [];
    });
}

/**
 * A staff role points at one of the school's roles, which a school made quietly does not have: give the current
 * school its built-in roles first (rows of another table, so the count of $class is unchanged).
 *
 * @param  class-string<Model>  $class
 */
function seedRolesFor(string $class): void
{
    if ($class === StaffRole::class) {
        app(BuiltInRoles::class)->seed();
    }
}

/**
 * One row made in school A (by $createInA, run as A) is visible to A and invisible to B through raw SQL.
 *
 * @param  Closure(School): mixed  $createInA
 */
function tableHidesFromOtherSchool(string $table, Closure $createInA): bool
{
    [$a, $b] = isolationSchools();
    ActsInSchool::as($a);
    $createInA($a);
    $seenByA = DB::table($table)->count();
    ActsInSchool::as($b);

    return $seenByA === 1 && DB::table($table)->count() === 0;
}

/**
 * As school A, a raw insert of $rowFor(B) (given a fresh id) is refused by row level security.
 *
 * @param  Closure(School): array<string, mixed>  $rowFor
 */
function tableRejectsForeignSchoolInsert(string $table, Closure $rowFor): bool
{
    [$a, $b] = isolationSchools();
    ActsInSchool::as($a);
    $row = [...$rowFor($b), 'id' => (string) Str::uuid7()];

    try {
        DB::transaction(fn () => DB::table($table)->insert($row));
    } catch (QueryException $e) {
        return str_contains($e->getMessage(), 'row-level security');
    }

    return false;
}

/**
 * As school B, an update and a delete of every row match none of school A's (made by $createInA, run as A).
 *
 * @param  Closure(School): mixed  $createInA
 */
function tableHidesFromOtherSchoolsWrites(string $table, Closure $createInA): bool
{
    [$a, $b] = isolationSchools();
    ActsInSchool::as($a);
    $createInA($a);
    ActsInSchool::as($b);
    $updated = DB::table($table)->update(['updated_at' => now()]);
    // A table the app role may not delete from at all (document_counters) needs no delete check.
    $deleted = DB::scalar("select has_table_privilege(current_user, ?, 'DELETE')", [$table]) === true ? DB::table($table)->delete() : 0;
    ActsInSchool::as($a);

    return $updated === 0 && $deleted === 0 && DB::table($table)->count() === 1;
}

/**
 * The three raw-SQL isolation checks for a table with no model, by name: a row built by $rowFor is hidden from,
 * not insertable by, and not updatable or deletable by another school.
 *
 * @param  Closure(School): array<string, mixed>  $rowFor
 */
function modelLessTableIsIsolated(string $table, Closure $rowFor): bool
{
    $insertIn = fn (School $school): bool => DB::table($table)->insert([...$rowFor($school), 'id' => (string) Str::uuid7()]);

    return tableHidesFromOtherSchool($table, $insertIn)
        && tableRejectsForeignSchoolInsert($table, $rowFor)
        && tableHidesFromOtherSchoolsWrites($table, $insertIn);
}

/**
 * Tenant tables that Platform writes with its own SQL and that have no model by design (the fees plan's notes). Each
 * builds a valid row for a school, so the raw-SQL isolation checks run on it by table name (modelLessTableIsIsolated).
 *
 * @return array<string, Closure(School): array<string, mixed>>
 */
function modelLessTenantTables(): array
{
    return [
        'document_counters' => fn (School $school): array => ['school_id' => $school->id, 'counter_key' => 'guard.rail', 'scope' => '2027'],
        'sms_usage_monthly' => fn (School $school): array => ['school_id' => $school->id, 'month' => '2027-01-01', 'count' => 3],
    ];
}

/**
 * Tenant tables (not global, not fixtures, not model-less by design) that are not the table of exactly one of the
 * given models.
 *
 * @param  list<string>  $tables
 * @param  list<class-string<Model>>  $models
 * @return list<string>
 */
function tenantTablesWithoutOneModel(array $tables, array $models): array
{
    $byTable = [];
    foreach ($models as $class) {
        $byTable[(new $class)->getTable()][] = $class;
    }

    $problems = [];
    foreach ($tables as $table) {
        if (in_array($table, GlobalTables::ALL, true) || str_starts_with($table, 'fixture_')) {
            continue;
        }

        $found = $byTable[$table] ?? [];

        if ($found === [] && array_key_exists($table, modelLessTenantTables())) {
            continue;
        }

        if ($found === []) {
            $problems[] = "tenant table [{$table}] has no model, so the isolation checks never run on it";
        } elseif (count($found) > 1) {
            $problems[] = "tenant table [{$table}] has ".count($found).' models ('.implode(', ', $found).'); it needs exactly one';
        }
    }

    sort($problems);

    return $problems;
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

it('walks the tenant models that exist', function (): void {
    // A floor: an empty or shrunken walk would pass every check above.
    expect(ModelWalker::tenantModels())->toContain(Staff::class, Guardian::class, Student::class, StaffRole::class, SchoolLogin::class, AuditEvent::class);
});

it('has exactly one walked tenant model for every tenant table', function (): void {
    // Without a model a tenant table gets the static schema checks but none of the isolation checks above.
    expect(tenantTablesWithoutOneModel(SchemaInspector::tableNames(), ModelWalker::tenantModels()))->toBe([]);
});

it('proves every model-less tenant table isolated by raw SQL', function (): void {
    foreach (modelLessTenantTables() as $table => $rowFor) {
        expect(SchemaInspector::tableNames())->toContain($table)
            ->and(modelLessTableIsIsolated($table, $rowFor))->toBeTrue("model-less tenant table [{$table}] is not isolated");
    }
});

it('fails the model-less checks for a table without row level security, and passes a good one', function (): void {
    $row = fn (School $school): array => ['school_id' => $school->id];

    expect(modelLessTableIsIsolated('fixture_bad_no_rls', $row))->toBeFalse()
        ->and(tableHidesFromOtherSchoolsWrites('fixture_bad_no_rls', fn (School $a) => DB::table('fixture_bad_no_rls')->insert([...$row($a), 'id' => (string) Str::uuid7()])))->toBeFalse()
        ->and(modelLessTableIsIsolated('fixture_parents', fn (School $school): array => ['school_id' => $school->id, 'name' => 'Model-less canary']))->toBeTrue();
});

it('catches a tenant table with no model, and one with two', function (): void {
    $problems = tenantTablesWithoutOneModel(['schools', 'staff', 'guardians', 'orphans', 'fixture_parents'], [Staff::class, Guardian::class, Guardian::class]);

    expect($problems)->toBe([
        'tenant table [guardians] has 2 models ('.Guardian::class.', '.Guardian::class.'); it needs exactly one',
        'tenant table [orphans] has no model, so the isolation checks never run on it',
    ]);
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
