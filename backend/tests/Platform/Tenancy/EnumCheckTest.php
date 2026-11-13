<?php

declare(strict_types=1);

use App\Platform\Authorization\Role;
use App\Platform\Database\EnumCases;
use App\Platform\Database\SchemaInspector;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Models\FixtureParent;
use Tests\Fixtures\Models\FixtureStatus;

it('rejects a value outside the PHP enum cases', function (): void {
    app(CurrentSchool::class)->set(School::factory()->create());

    foreach (FixtureStatus::cases() as $case) {
        expect(FixtureParent::create(['name' => $case->value, 'status' => $case->value])->status)->toBe($case->value);
    }

    expect(FixtureParent::create(['name' => 'default'])->refresh()->status)->toBe('open');

    expect(fn () => DB::transaction(fn () => FixtureParent::create(['name' => 'bad', 'status' => 'archived'])))
        ->toThrow(QueryException::class, 'fixture_parents_status_check');
});

enum QuotedStatus: string
{
    case Odd = "it's";
    case Plain = 'plain';
}

it('writes an enum comment on the column and doubles single quotes in the CHECK values', function (): void {
    $connection = DB::connection('pgsql_owner');
    $connection->getSchemaBuilder(); // loads the schema grammar
    $blueprint = new Blueprint($connection, 'quoted_things');
    $blueprint->create();
    $blueprint->enum_check('status', QuotedStatus::class);

    $sql = implode("\n", array_filter($blueprint->toSql(), is_string(...)));

    expect($sql)->toContain("in ('it''s', 'plain')")
        ->toContain('comment on column "quoted_things"."status" is \'enum:QuotedStatus\'');

    // And the comment on a real fixture column is what the schema inspector reads.
    expect(dbStrings("select col_description('fixture_parents'::regclass, attnum) from pg_attribute where attrelid = 'fixture_parents'::regclass and attname = 'status'"))->toBe(['enum:Tests\Fixtures\Models\FixtureStatus']);
});

it('limits a column to the subset an enum method returns, and records the method for check 7', function (): void {
    $connection = DB::connection('pgsql_owner');
    $connection->getSchemaBuilder(); // loads the schema grammar
    $blueprint = new Blueprint($connection, 'subset_things');
    $blueprint->create();
    $blueprint->enum_check('role', Role::class, 'staff');

    $sql = implode("\n", array_filter($blueprint->toSql(), is_string(...)));

    expect($sql)->toContain("check (\"role\" in ('school_admin', 'principal', 'accountant', 'facilitator', 'librarian'))");
    expect($sql)->toContain("is 'enum:App\\Platform\\Authorization\\Role::staff'");
    expect(str_contains($sql, "'parent'"))->toBeFalse();

    // staff_roles is built this way, and the inspector accepts it (it compares against Role::staff()).
    expect(dbStrings("select col_description('staff_roles'::regclass, attnum) from pg_attribute where attrelid = 'staff_roles'::regclass and attname = 'role'"))
        ->toBe(['enum:App\\Platform\\Authorization\\Role::staff']);
    expect(SchemaInspector::violations(['staff_roles']))->toBe([]);
});

it('reports an enum comment that names a method the enum does not have', function (): void {
    expect(fn () => EnumCases::of(Role::class, 'nope'))->toThrow(InvalidArgumentException::class, 'Role::nope');
});

it('rebuilds the CHECK of an existing enum column from the enum as it is now', function (): void {
    $connection = DB::connection('pgsql_owner');
    $connection->getSchemaBuilder(); // loads the schema grammar
    $blueprint = new Blueprint($connection, 'quoted_things');
    $blueprint->replaceEnumCheck('status', QuotedStatus::class);

    expect(array_values(array_filter($blueprint->toSql(), is_string(...))))->toBe([
        'alter table "quoted_things" drop constraint if exists "quoted_things_status_check"',
        'alter table "quoted_things" add constraint "quoted_things_status_check" check ("status" in (\'it\'\'s\', \'plain\'))',
        'comment on column "quoted_things"."status" is \'enum:QuotedStatus\'',
    ]);
});
