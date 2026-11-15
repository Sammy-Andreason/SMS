<?php

declare(strict_types=1);

use App\Platform\Database\SchemaInspector;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\Models\FixtureMoney;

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

it('round-trips Money through a bigint column with MoneyCast', function (): void {
    [$school] = twoSchools();

    $read = inSchool($school, function (): array {
        $row = FixtureMoney::query()->create(['amount' => Money::chhetrum(1_400_050), 'paid_amount' => Money::ngultrum(14_000), 'refund_amount' => null]);
        $fresh = FixtureMoney::query()->findOrFail($row->id);

        return [$fresh->amount, $fresh->paid_amount, $fresh->refund_amount, DB::table('fixture_money')->where('id', $row->id)->value('amount')];
    });

    expect($read[0])->toEqual(Money::chhetrum(1_400_050))
        ->and($read[1])->toEqual(Money::ngultrum(14_000))
        ->and($read[2])->toBeNull()
        ->and($read[3])->toBe(1_400_050);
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

    // On an existing table (Schema::table) the column must be added before its CHECK can name it.
    $column = strpos($sql, 'add column "unit_amount"');
    $check = strpos($sql, 'add constraint "things_unit_amount_sign"');
    expect($column)->toBeInt()
        ->and($check)->toBeInt()
        ->and($column < $check)->toBeTrue($sql);
});
