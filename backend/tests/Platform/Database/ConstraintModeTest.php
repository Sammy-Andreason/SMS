<?php

declare(strict_types=1);

use App\Platform\Database\ConstraintMode;
use App\Platform\Database\Violation;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\Money\ChecksBooksAfterEach;

/*
 * The deferred checks run now (ARCHITECTURE 3.4; plan, M8 of the Phase B review): one constraint by its name, so a
 * module's Action (the ledger's balance, C7a's payment lines) checks its own at its own call, or all of them, as a
 * commit would. The fixture table's two deferred checks stand in for a module's: each refuses a row whose own column
 * is below zero, raised under its own name.
 */

/** A school set, so a row of the fixture table (a tenant table) can be written there. */
function deferredChecksTable(): void
{
    ChecksBooksAfterEach::leaveUnchecked('rows the deferred checks refuse are left for a commit the test never reaches, on purpose');
    ActsInSchool::as(School::factory()->create());
}

/** @param  array<string, int>  $values */
function deferredRow(array $values): void
{
    DB::table('fixture_deferred_checks')->insert(['id' => (string) Str::uuid7(), 'school_id' => app(CurrentSchool::class)->id(), ...$values]);
}

/**
 * The constraint the call refused under, or null when it ran clean.
 *
 * @param  Closure(): void  $call
 */
function refusedConstraint(Closure $call): ?string
{
    try {
        DB::transaction($call);
    } catch (QueryException $e) {
        return Violation::constraint($e);
    }

    return null;
}

it('runs one named deferred check now, and leaves it and the others deferred', function (): void {
    deferredChecksTable();

    expect(refusedConstraint(function (): void {
        deferredRow(['first' => -1]);
        ConstraintMode::check('fixture_deferred_first');
    }))->toBe('fixture_deferred_first')
        // The other check is left for the commit: a row only it refuses passes a check of the first.
        ->and(refusedConstraint(function (): void {
            deferredRow(['second' => -1]);
            ConstraintMode::check('fixture_deferred_first');
        }))->toBeNull()
        // And the named one is deferred again after its check: a later bad row waits for the next check.
        ->and(refusedConstraint(function (): void {
            ConstraintMode::check('fixture_deferred_first');
            deferredRow(['first' => -1]);
        }))->toBeNull();
});

it('runs every deferred check now, as a commit would, and defers them again', function (): void {
    deferredChecksTable();

    expect(refusedConstraint(function (): void {
        deferredRow(['second' => -1]);
        ConstraintMode::checkAll();
    }))->toBe('fixture_deferred_second')
        ->and(refusedConstraint(function (): void {
            ConstraintMode::checkAll();
            deferredRow(['first' => -1, 'second' => -1]);
        }))->toBeNull();
});

it('takes a constraint name only, never SQL', function (string $name): void {
    expect(fn () => ConstraintMode::check($name))->toThrow(LogicException::class);
})->with(['empty' => '', 'two statements' => 'fixture_deferred_first; drop table fixture_deferred_checks', 'quoted' => '"fixture_deferred_first"', 'upper case' => 'FIXTURE_DEFERRED_FIRST', 'leading digit' => '1fixture']);
