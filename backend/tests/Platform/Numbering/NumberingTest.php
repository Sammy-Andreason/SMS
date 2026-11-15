<?php

declare(strict_types=1);

use App\Platform\Numbering\NotInTransaction;
use App\Platform\Numbering\NumberFormat;
use App\Platform\Numbering\Numbering;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Numbering::next() in its own transaction (a savepoint inside the test's wrapper), as $school. */
function nextNumber(School $school, string $counterKey, string $scope): int
{
    return inSchool($school, fn (): int => DB::transaction(fn (): int => app(Numbering::class)->next($counterKey, $scope)));
}

it('numbers are gapless and per school', function (): void {
    $a = School::factory()->create();
    $b = School::factory()->create();

    expect([nextNumber($a, 'fees.receipt', '2027'), nextNumber($a, 'fees.receipt', '2027'), nextNumber($a, 'fees.receipt', '2027')])
        ->toBe([1, 2, 3])
        // Another school, another scope and another counter each start at 1.
        ->and(nextNumber($b, 'fees.receipt', '2027'))->toBe(1)
        ->and(nextNumber($a, 'fees.receipt', '2028'))->toBe(1)
        ->and(nextNumber($a, 'ledger.journal', '2027'))->toBe(1)
        ->and(nextNumber($a, 'fees.receipt', '2027'))->toBe(4)
        ->and(nextNumber($b, 'fees.receipt', '2027'))->toBe(2)
        // Several numbers in one transaction follow on too.
        ->and(inSchool($a, fn (): array => DB::transaction(fn (): array => [
            app(Numbering::class)->next('fees.receipt', '2027'),
            app(Numbering::class)->next('fees.receipt', '2027'),
        ])))->toBe([5, 6])
        // Each school sees only its own counters, and cannot write one of another school's (the table has no
        // model, so the guard rails' isolation checks do not walk it; this is them).
        ->and(inSchool($b, fn () => DB::table('document_counters')->count()))->toBe(1)
        ->and(inSchool($b, fn () => DB::table('document_counters')->where('school_id', $a->id)->update(['next_value' => 1])))->toBe(0);
    expect(fn () => inSchool($b, fn () => DB::transaction(function () use ($a): void {
        DB::table('document_counters')->insert(['id' => (string) Str::uuid7(), 'school_id' => $a->id, 'counter_key' => 'stolen', 'scope' => '2027']);
    })))->toThrow(QueryException::class, 'row-level security');
});

it('a rolled-back transaction consumes no number', function (): void {
    $school = School::factory()->create();
    expect(nextNumber($school, 'fees.receipt', '2027'))->toBe(1);

    $taken = null;
    // Arrow functions copy what they capture, so each closure takes $taken by reference.
    expect(function () use ($school, &$taken): never {
        inSchool($school, function () use (&$taken): never {
            DB::transaction(function () use (&$taken): never {
                $taken = app(Numbering::class)->next('fees.receipt', '2027');

                throw new RuntimeException('the document failed');
            });
        });
    })->toThrow(RuntimeException::class, 'the document failed');

    expect($taken)->toBe(2)
        ->and(nextNumber($school, 'fees.receipt', '2027'))->toBe(2);

    // A counter whose first use rolled back leaves no row behind, so it still starts at 1.
    expect(fn () => inSchool($school, fn () => DB::transaction(function (): never {
        app(Numbering::class)->next('ledger.journal', '2027');

        throw new RuntimeException('the journal failed');
    })))->toThrow(RuntimeException::class);
    expect(nextNumber($school, 'ledger.journal', '2027'))->toBe(1);
});

it('next() outside a transaction throws', function (): void {
    $school = School::factory()->create();

    // The test's own wrapping transaction is the baseline: at that level next() has no transaction of its own.
    expect(fn () => inSchool($school, fn () => app(Numbering::class)->next('fees.receipt', '2027')))
        ->toThrow(NotInTransaction::class)
        ->and(inSchool($school, fn () => DB::table('document_counters')->count()))->toBe(0)
        ->and(nextNumber($school, 'fees.receipt', '2027'))->toBe(1);
});

it('formats a number from the pattern', function (): void {
    expect(NumberFormat::apply('RCT-{FY}-{000000}', 123, ['FY' => '2027']))->toBe('RCT-2027-000123')
        ->and(NumberFormat::apply('JV/{FY}/{0000}', 7, ['FY' => '2027-28']))->toBe('JV/2027-28/0007')
        ->and(NumberFormat::apply('{SCHOOL}-PV-{00}', 4, ['SCHOOL' => 'ABC']))->toBe('ABC-PV-04')
        // A number wider than its zero run is printed whole, never cut.
        ->and(NumberFormat::apply('RF-{000}', 12345, []))->toBe('RF-12345')
        // A pattern with no zero run, a token the caller did not give, or a number below 1 is a programming error.
        ->and(fn () => NumberFormat::apply('RCT-{FY}', 1, ['FY' => '2027']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => NumberFormat::apply('RCT-{FY}-{000000}', 1, []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => NumberFormat::apply('RCT-{0000}-{000000}', 1, []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => NumberFormat::apply('RCT-{000000}', 0, []))->toThrow(InvalidArgumentException::class);
});
