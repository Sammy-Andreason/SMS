<?php

declare(strict_types=1);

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
