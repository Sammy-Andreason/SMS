<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

function blueprintFor(string $table): Blueprint
{
    $connection = DB::connection();
    $connection->getSchemaBuilder(); // gives the connection its schema grammar

    return new Blueprint($connection, $table);
}

function sqlOf(Blueprint $blueprint): string
{
    return implode("\n", array_filter($blueprint->toSql(), is_string(...)));
}

it('refuses a column that is not a name in every macro that takes columns', function (Closure $use): void {
    $blueprint = blueprintFor('things');
    $use($blueprint);

    expect(fn () => $blueprint->toSql())->toThrow(InvalidArgumentException::class);
})->with([
    'uniqueWhere' => [fn (Blueprint $table) => $table->uniqueWhere('things_one', ['school_id', 7], 'true')],
    'indexWhere' => [fn (Blueprint $table) => $table->indexWhere('things_live', ['school_id', 7], 'true')],
    'immutableColumns' => [fn (Blueprint $table) => $table->immutableColumns(['school_id', 7])],
    'immutableColumns, none' => [fn (Blueprint $table) => $table->immutableColumns([])],
    'matchingChildren' => [fn (Blueprint $table) => $table->matchingChildren('matching_kids', 'kids', 'thing_id', 'other_id', 'others', [7])],
    'freezeOnceSet' => [fn (Blueprint $table) => $table->freezeOnceSet('')],
]);

it('creates a partial index that is not unique, under its whole name, over the rows its condition covers', function (): void {
    $blueprint = blueprintFor('things');
    $blueprint->indexWhere('things_live_by_day', ['school_id', 'live_on'], 'live_on is not null');

    expect(sqlOf($blueprint))->toBe('create index "things_live_by_day" on "things" ("school_id", "live_on") where live_on is not null');
});

it('names an immutable-columns trigger after its table and never interpolates a value', function (): void {
    $blueprint = blueprintFor('things');
    $blueprint->immutableColumns(['year_id', 'class_id']);
    $sql = sqlOf($blueprint);

    expect($sql)->toContain('before update on "things"')
        ->and($sql)->toContain("'things_immutable: year_id, class_id cannot change'")
        ->and($sql)->toContain('new."year_id" is distinct from old."year_id"');
});

it('names a freeze-once-set trigger after its table and column, runs it after every BEFORE trigger, and never interpolates a value', function (): void {
    $blueprint = blueprintFor('things');
    $blueprint->freezeOnceSet('ended_at');
    $sql = sqlOf($blueprint);

    expect($sql)->toContain('create trigger "things_frozen_once_ended_at" after update on "things" for each row')
        ->and($sql)->toContain("'things_frozen_once_ended_at: a row of things with ended_at set cannot change'")
        ->and($sql)->toContain('old."ended_at" is not null and to_jsonb(new) is distinct from to_jsonb(old)');
});

it('defers a matching-children trigger to the end of the transaction', function (): void {
    $blueprint = blueprintFor('things');
    $blueprint->matchingChildren('matching_kids', 'kids', 'thing_id', 'other_id', 'others', ['year_id']);
    $sql = sqlOf($blueprint);

    expect($sql)->toContain('create constraint trigger "things_matching_kids" after update of "year_id" on "things" deferrable initially deferred')
        ->and($sql)->toContain("'things_matching_kids: ");
});
