<?php

declare(strict_types=1);

use App\Platform\Authorization\Role;
use App\Platform\Database\NotInTransaction;
use App\Platform\Numbering\NumberFormat;
use App\Platform\Numbering\Numbering;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;
use Tests\Support\Numbers;

it('numbers are gapless and per school', function (): void {
    [$a, $b] = twoSchools();

    expect([Numbers::next($a), Numbers::next($a), Numbers::next($a)])->toBe([1, 2, 3])
        ->and(Numbers::next($b))->toBe(1)
        ->and(Numbers::next($a))->toBe(4)
        ->and(Numbers::next($b))->toBe(2);
});

it('counts each counter and each scope on its own', function (): void {
    $school = School::factory()->create();
    Numbers::next($school);

    expect(Numbers::next($school, 'fees.receipt', '2028'))->toBe(1)
        ->and(Numbers::next($school, 'ledger.journal', '2027'))->toBe(1)
        ->and(Numbers::next($school))->toBe(2);
});

it('gives several numbers in one transaction in sequence', function (): void {
    $school = School::factory()->create();

    expect(inSchool($school, fn (): array => DB::transaction(fn (): array => [
        app(Numbering::class)->next('fees.receipt', '2027'),
        app(Numbering::class)->next('fees.receipt', '2027'),
    ])))->toBe([1, 2]);
});

it('gives the next number formatted with the school\'s pattern setting', function (): void {
    $school = School::factory()->create();
    $pattern = inSchool($school, fn (): string => app(Settings::class)->string('ledger.journal.format'));

    $numbers = inSchool($school, fn (): array => DB::transaction(fn (): array => [
        app(Numbering::class)->formatted('journal', 'ledger.journal.format', '2027'),
        app(Numbering::class)->formatted('journal', 'ledger.journal.format', '2027'),
    ]));

    // The number taken, and the document number the pattern makes of it with the year's name as {FY}.
    expect(array_map(fn ($n): array => [$n->sequence, $n->number], $numbers))->toBe([
        [1, NumberFormat::apply($pattern, 1, ['FY' => '2027'])],
        [2, NumberFormat::apply($pattern, 2, ['FY' => '2027'])],
    ])->and($numbers[0]->number)->toContain('2027');
});

it('a rolled-back transaction consumes no number', function (): void {
    $school = School::factory()->create();
    $failing = fn (string $counterKey) => fn () => inSchool($school, fn () => DB::transaction(function () use ($counterKey): never {
        app(Numbering::class)->next($counterKey, '2027');

        throw new RuntimeException('the document failed');
    }));

    Numbers::next($school);
    expect($failing('fees.receipt'))->toThrow(RuntimeException::class, 'the document failed')
        ->and(Numbers::next($school))->toBe(2)
        // A counter whose first use rolled back leaves no row behind, so it still starts at 1.
        ->and($failing('ledger.journal'))->toThrow(RuntimeException::class)
        ->and(Numbers::next($school, 'ledger.journal'))->toBe(1);
});

it('next() outside a transaction throws', function (): void {
    $school = School::factory()->create();

    // The test's own wrapping transaction is the baseline: at that level next() has no transaction of its own.
    expect(fn () => inSchool($school, fn () => app(Numbering::class)->next('fees.receipt', '2027')))
        ->toThrow(NotInTransaction::class, 'Numbering::next() for [fees.receipt] runs only inside the transaction that saves its document.')
        ->and(inSchool($school, fn () => DB::table('document_counters')->count()))->toBe(0)
        ->and(Numbers::next($school))->toBe(1);
});

it('refuses an empty counter key or scope', function (string $counterKey, string $scope): void {
    $school = School::factory()->create();

    expect(fn () => Numbers::next($school, $counterKey, $scope))->toThrow(LogicException::class)
        ->and(inSchool($school, fn () => DB::table('document_counters')->count()))->toBe(0);
})->with([
    'no counter key' => ['', '2027'],
    'no scope' => ['fees.receipt', ''],
]);

it('formats a number from the pattern', function (): void {
    expect(NumberFormat::apply('RCT-{FY}-{000000}', 123, ['FY' => '2027']))->toBe('RCT-2027-000123')
        ->and(NumberFormat::apply('JV/{FY}/{0000}', 7, ['FY' => '2027-28']))->toBe('JV/2027-28/0007')
        ->and(NumberFormat::apply('{SCHOOL}-PV-{00}', 4, ['SCHOOL' => 'ABC']))->toBe('ABC-PV-04')
        // A number wider than its zero run is printed whole, never cut.
        ->and(NumberFormat::apply('RF-{000}', 12345, []))->toBe('RF-12345');
});

it('reads a number\'s place back from its text, in PostgreSQL, for one scope (C14: the receipt register)', function (): void {
    $read = fn (string $pattern, string $number, string $fy = '2027-28'): ?int => (fn (mixed $seq): ?int => is_int($seq) ? $seq : null)(
        DB::scalar('select (substring(?::text from ?::text))::int', [$number, NumberFormat::sequencePattern($pattern, ['FY' => $fy])]));

    expect(NumberFormat::sequencePattern('RCT-{FY}-{000000}', ['FY' => '2027-28']))->toBe('^RCT\\-2027\\-28\\-([0-9]+)$')
        ->and($read('RCT-{FY}-{000000}', NumberFormat::apply('RCT-{FY}-{000000}', 123, ['FY' => '2027-28'])))->toBe(123)
        // Every character a regex gives a meaning is taken literally, and the number may be wider than its run.
        ->and($read('R.(x)+[{FY}]*?^$|\\{00}', 'R.(x)+[2027-28]*?^$|\\12345'))->toBe(12345)
        ->and($read('R.{FY}/{00}', 'RX2027-28/01'))->toBeNull()
        // Another scope's number, another pattern's, a part only: not this scope's.
        ->and($read('RCT-{FY}-{000000}', 'RCT-2028-000001'))->toBeNull()
        ->and($read('RCT-{FY}-{000000}', 'R/2027-28/0001'))->toBeNull()
        ->and($read('RCT-{FY}-{000000}', 'XRCT-2027-28-000001'))->toBeNull()
        ->and($read('RCT-{FY}-{000000}', 'RCT-2027-28-000001-2'))->toBeNull()
        ->and(fn () => NumberFormat::sequencePattern('RCT-{SCHOOL}-{000000}', ['FY' => '2027']))->toThrow(InvalidArgumentException::class);
});

it('says how many numbers a counter issued in a scope, and its scopes', function (): void {
    $school = School::factory()->create();
    Numbers::next($school, 'fees.receipt', '2027');
    Numbers::next($school, 'fees.receipt', '2027');
    Numbers::next($school, 'fees.receipt', '2026');

    inSchool($school, function (): void {
        $numbering = app(Numbering::class);
        expect($numbering->issued('fees.receipt', '2027'))->toBe(2)
            ->and($numbering->issued('fees.receipt', '2026'))->toBe(1)
            ->and($numbering->issued('fees.receipt', '2028'))->toBe(0)
            ->and($numbering->issued('ledger.journal', '2027'))->toBe(0)
            ->and($numbering->scopes('fees.receipt'))->toBe(['2026', '2027'])
            ->and($numbering->scopes('ledger.journal'))->toBe([]);
    });
});

it('refuses a pattern it cannot fill whole', function (string $pattern, int $number): void {
    expect(fn () => NumberFormat::apply($pattern, $number, ['FY' => '2027']))->toThrow(InvalidArgumentException::class);
})->with([
    'no zero run' => ['RCT-{FY}', 1],
    'two zero runs' => ['RCT-{0000}-{000000}', 1],
    'a token not given' => ['RCT-{SCHOOL}-{000000}', 1],
    'empty braces' => ['RCT-{}-{000000}', 1],
    'an unclosed token' => ['RCT-{FY-{000000}', 1],
    'an unclosed brace at the end' => ['RCT-{000000}-{FY', 1],
    'a stray closing brace' => ['RCT-FY}-{000000}', 1],
    'a number below 1' => ['RCT-{000000}', 0],
]);

it('a counter can only step forward by one: never reset, skipped or deleted', function (): void {
    $school = School::factory()->create();
    Numbers::next($school);
    Numbers::next($school);

    inSchool($school, function (): void {
        foreach (['next_value = 1', 'next_value = next_value + 2', 'next_value = next_value - 1'] as $set) {
            expectViolation(fn () => DB::update("update document_counters set {$set}"), 'document_counters_step');
        }
        // Touching the row without moving it is fine (as the isolation guard rail does).
        DB::transaction(fn () => DB::update('update document_counters set updated_at = now()'));

        foreach (['delete from document_counters', 'truncate document_counters'] as $sql) {
            expect(fn () => DB::transaction(fn () => DB::statement($sql)))->toThrow(QueryException::class, 'permission denied');
        }
    });

    // The trigger names no role, so the owner is held to the same step; the counter carries on where it was.
    expect(Numbers::next($school))->toBe(3);
});

it('a counter keeps its key, scope and school: it cannot be re-keyed to start again at 1', function (): void {
    [$school, $other] = twoSchools();
    Numbers::next($school);
    Numbers::next($school);

    inSchool($school, function () use ($other): void {
        foreach ([
            ['counter_key' => 'fees.other'],
            ['scope' => 'another-year'],
            ['school_id' => $other->id],
        ] as $change) {
            expectViolation(fn () => DB::table('document_counters')->update($change), 'document_counters_step');
        }
    });

    expect(Numbers::next($school))->toBe(3);
});

it('lets a number pattern setting save exactly the patterns NumberFormat can apply', function (string $pattern): void {
    $applies = true;
    try {
        NumberFormat::apply($pattern, 1, ['FY' => '2027']);
    } catch (InvalidArgumentException) {
        $applies = false;
    }

    expect(Validator::make(['value' => $pattern], ['value' => [NumberFormat::rule('FY')]])->passes())->toBe($applies, $pattern);
})->with([
    'the default receipt' => ['RCT-{FY}-{000000}'],
    'no token' => ['JV-{0000}'],
    'the run first' => ['{00}/{FY}'],
    'no zero run' => ['RCT-{FY}'],
    'two zero runs' => ['RCT-{000}-{000}'],
    'an unknown token' => ['RCT-{YEAR}-{0000}'],
    'a stray open brace' => ['RCT-{FY-{0000}'],
    'a stray close brace' => ['RCT-FY}-{0000}'],
    'nested braces' => ['RCT-{{0000}}'],
    'empty braces' => ['RCT-{}-{0000}'],
    'a zero run with a letter' => ['RCT-{000A}'],
    'a trailing line break' => ["RCT-{0000}\n"],
    'plain text' => ['RECEIPT'],
]);

it('refuses to save a number pattern setting that could not number a document', function (): void {
    Fixtures::enableSwitchableModules();
    $school = School::factory()->create();
    $admin = ActsInSchool::userWithRole($school, Role::SchoolAdmin);
    $save = function (string $pattern) use ($school, $admin): void {
        try {
            ActsInSchool::signedIn($school, $admin);
            app(SaveSetting::class)->handle('annex.receipt_format', $pattern);
        } finally {
            ActsInSchool::none();
        }
    };

    expect(refusedWith(fn () => $save('ANX-{FY}')))->toBe('annex.receipt_format|settings.invalid')
        ->and(refusedWith(fn () => $save('ANX-{FY}-{0000')))->toBe('annex.receipt_format|settings.invalid');

    $save('ANX/{FY}/{00000}');
    expect(inSchool($school, fn () => NumberFormat::apply(app(Settings::class)->string('annex.receipt_format'), 7, ['FY' => '2027'])))->toBe('ANX/2027/00007');
});
