<?php

declare(strict_types=1);

use App\Platform\Database\SchemaInspector;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** @param  array<string, int|null>  $amounts */
function insertFixtureMoney(School $school, array $amounts): void
{
    DB::table('fixture_money')->insert(['id' => (string) Str::uuid7(), 'school_id' => $school->id, 'amount' => 0, 'paid_amount' => 1, ...$amounts]);
}

it('makes a bigint money column that refuses a negative amount, or zero when it must be positive', function (): void {
    [$school] = twoSchools();

    inSchool($school, function () use ($school): void {
        insertFixtureMoney($school, ['amount' => 0, 'paid_amount' => 1, 'refund_amount' => null]);
        insertFixtureMoney($school, ['amount' => 1_400_000, 'paid_amount' => 1_400_000, 'refund_amount' => 0]);

        expectViolation(fn () => insertFixtureMoney($school, ['amount' => -1]), 'fixture_money_amount_sign');
        expectViolation(fn () => insertFixtureMoney($school, ['paid_amount' => 0]), 'fixture_money_paid_amount_sign');
        expectViolation(fn () => insertFixtureMoney($school, ['refund_amount' => -1]), 'fixture_money_refund_amount_sign');

        expect(DB::table('fixture_money')->count())->toBe(2);
    });

    expect(SchemaInspector::violations(['fixture_money']))->toBe([]);
});

it('names a money column amount or *_amount', function (): void {
    $connection = DB::connection();
    $connection->getSchemaBuilder();

    foreach (['price', 'amounts', 'amount_due'] as $column) {
        expect(fn () => (new Blueprint($connection, 'things'))->money($column))->toThrow(InvalidArgumentException::class, null, $column);
    }

    $blueprint = new Blueprint($connection, 'things');
    $blueprint->money('unit_amount', positive: true);
    $sql = implode("\n", array_filter($blueprint->toSql(), is_string(...)));

    expect($sql)->toContain('"unit_amount" bigint not null')
        ->toContain('add constraint "things_unit_amount_sign" check ("unit_amount" > 0)');
});
