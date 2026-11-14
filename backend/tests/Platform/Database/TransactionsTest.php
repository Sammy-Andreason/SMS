<?php

declare(strict_types=1);

use App\Platform\Database\Transactions;
use Illuminate\Support\Facades\DB;

it('runs a callback in its own transaction (a savepoint inside another), or inline while flat', function (): void {
    $outer = DB::transactionLevel();

    expect(Transactions::run(fn (): int => DB::transactionLevel()))->toBe($outer + 1);

    $levels = Transactions::flat(fn (): array => [DB::transactionLevel(), Transactions::run(fn (): int => DB::transactionLevel())]);
    expect($levels)->toBe([$outer, $outer]);

    // Flat ends with its callback.
    expect(Transactions::run(fn (): int => DB::transactionLevel()))->toBe($outer + 1);
});

it('ends flat mode even when its callback throws, and restores an outer flat', function (): void {
    $outer = DB::transactionLevel();

    expect(fn () => Transactions::flat(fn () => throw new RuntimeException('refused')))->toThrow(RuntimeException::class);
    expect(Transactions::run(fn (): int => DB::transactionLevel()))->toBe($outer + 1);

    $inner = Transactions::flat(function () use ($outer): int {
        Transactions::flat(fn (): null => null);

        return Transactions::run(fn (): int => DB::transactionLevel()) - $outer;
    });
    expect($inner)->toBe(0);
});

it('refuses to run flat outside a transaction', function (): void {
    // The test's own wrapping transaction is always open here, so the connection is made to report none.
    DB::shouldReceive('transactionLevel')->andReturn(0);

    expect(fn () => Transactions::flat(fn (): null => null))->toThrow(LogicException::class);
});
