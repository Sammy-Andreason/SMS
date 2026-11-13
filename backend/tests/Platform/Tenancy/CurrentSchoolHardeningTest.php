<?php

declare(strict_types=1);

use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Models\FixtureParent;

it('keeps the callback\'s own exception when it throws with a transaction left open, and still restores the school', function (): void {
    $current = app(CurrentSchool::class);
    [$a, $b] = twoSchools();
    $current->set($a);
    $level = DB::transactionLevel();

    // Restoring the school is refused inside a transaction; that refusal used to replace the real error.
    expect(fn () => $current->run($b, function (): never {
        DB::beginTransaction();
        FixtureParent::factory()->create(['name' => 'never committed']);

        throw new RuntimeException('boom');
    }))->toThrow(RuntimeException::class, 'boom');

    // The transaction the callback abandoned is rolled back, and the caller is back in its own school.
    expect(DB::transactionLevel())->toBe($level)
        ->and($current->id())->toBe($a->id)
        ->and(dbSchoolSetting())->toBe($a->id)
        ->and(inSchool($b, fn (): int => FixtureParent::query()->count()))->toBe(0);
});

it('lets the transaction baseline be moved only while running tests', function (): void {
    CurrentSchool::useTransactionBaseline(DB::transactionLevel());
    app()->detectEnvironment(fn (): string => 'production');

    // In production it would switch the "no school switch inside a transaction" guard off.
    expect(fn () => CurrentSchool::useTransactionBaseline(5))->toThrow(LogicException::class);
});

it('mirrors the current school into the log context', function (): void {
    $current = app(CurrentSchool::class);
    [$a, $b] = twoSchools();

    expect(Context::get('school_id'))->toBeNull();
    $current->set($a);
    expect(Context::get('school_id'))->toBe($a->id);
    expect($current->run($b, fn (): mixed => Context::get('school_id')))->toBe($b->id);
    expect(Context::get('school_id'))->toBe($a->id);
    $current->clear();
    expect(Context::has('school_id'))->toBeFalse();
});

it('never lets Eloquent put a row into another school', function (): void {
    [$a, $b] = twoSchools();

    // Mass assignment cannot name the school at all: the row lands in the current one.
    $created = inSchool($a, fn (): FixtureParent => FixtureParent::query()->create(['name' => 'x', 'school_id' => $b->id]));
    expect($created->school_id)->toBe($a->id);

    // Set by force, BelongsToSchool keeps it, and the policy's WITH CHECK refuses the insert.
    $forced = function () use ($a, $b): void {
        inSchool($a, fn (): bool => DB::transaction(fn (): bool => (new FixtureParent)->forceFill(['name' => 'y', 'school_id' => $b->id])->save()));
    };
    expect($forced)->toThrow(QueryException::class, 'row-level security');
    expect(inSchool($b, fn (): int => FixtureParent::query()->count()))->toBe(0);
});
