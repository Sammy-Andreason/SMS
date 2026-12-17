<?php

declare(strict_types=1);

use App\Modules\Leave\Ledger\LeaveLedgerWriter;
use App\Modules\Leave\LedgerKind;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\LeaveReturn;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Models\LeaveYearOpening;
use App\Modules\People\Models\Staff;
use App\Platform\Database\NotInTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\ArchitectureRules;
use Tests\Support\SourceFile;

beforeEach(function (): void {
    Carbon::setTestNow('2027-03-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('refuses a ledger line written outside LeaveLedgerWriter', function (): void {
    expect(ArchitectureRules::leaveLedgerWriters(SourceFile::cached(['app'])))->toBe([]);
});

it('catches a ledger line written outside the writer (canary)', function (): void {
    $line = 'use App\Modules\Leave\Models\LeaveLedgerLine;';
    $caught = ArchitectureRules::leaveLedgerWriters([
        SourceFile::snippet('app/Modules/Leave/Actions/A.php', 'namespace App\Modules\Leave\Actions; '.$line.' class A { function f() { LeaveLedgerLine::create([]); } }'),
        SourceFile::snippet('app/Modules/Leave/Actions/B.php', 'namespace App\Modules\Leave\Actions; '.$line.' class B { function f() { (new LeaveLedgerLine)->save(); } }'),
        SourceFile::snippet('app/Modules/Leave/Queries/C.php', 'namespace App\Modules\Leave\Queries; '.$line.' class C { function f() { LeaveLedgerLine::query()->insert([]); } }'),
        // The writer's own file may.
        SourceFile::snippet(ArchitectureRules::LEAVE_LEDGER_WRITER, 'namespace App\Modules\Leave\Ledger; '.$line.' class LeaveLedgerWriter { function f() { LeaveLedgerLine::query()->create([]); new LeaveLedgerLine; } }'),
    ]);

    expect($caught)->toBe([
        'app/Modules/Leave/Actions/A.php:1 writes with LeaveLedgerLine::create(); only LeaveLedgerWriter writes the leave ledger',
        'app/Modules/Leave/Actions/B.php:1 makes a new LeaveLedgerLine; only LeaveLedgerWriter writes the leave ledger',
        'app/Modules/Leave/Queries/C.php:1 writes the leave ledger with ->insert(); only LeaveLedgerWriter writes it',
    ]);
});

/**
 * A staff member and a type of the current school, with a 2027 opening of that type for them (no lines).
 *
 * @return array{Staff, LeaveType, LeaveYearOpening}
 */
function ledgerFixture(): array
{
    $staff = Staff::factory()->create();
    $type = LeaveType::factory()->create();
    $opening = LeaveYearOpening::factory()->create(['staff_id' => $staff->id, 'leave_type_id' => $type->id]);

    return [$staff, $type, $opening];
}

it('refuses a writer call without the staff row locked or outside a transaction', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    [$staff, $type, $opening] = ledgerFixture();
    $other = Staff::factory()->create();
    $writer = app(LeaveLedgerWriter::class);
    $notLocked = 'written only with the staff row locked';

    // Outside any transaction: neither the lock nor a write.
    expect(fn () => $writer->lock($staff->id))->toThrow(NotInTransaction::class)
        ->and(fn () => $writer->grant($opening, 10))->toThrow(NotInTransaction::class);

    // In a transaction with no lock, or another person's.
    expect(fn () => DB::transaction(fn () => $writer->grant($opening, 10)))->toThrow(LogicException::class, $notLocked)
        ->and(fn () => DB::transaction(function () use ($writer, $other, $opening): void {
            $writer->lock($other->id);
            $writer->grant($opening, 10);
        }))->toThrow(LogicException::class, $notLocked);

    // A lock taken in a savepoint that was rolled back is no longer held (PostgreSQL released it).
    expect(fn () => DB::transaction(function () use ($writer, $staff, $opening): void {
        try {
            DB::transaction(function () use ($writer, $staff): void {
                $writer->lock($staff->id);

                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
        }
        $writer->grant($opening, 10);
    }))->toThrow(LogicException::class, $notLocked);

    // A lock of a transaction that has committed is not held by the next one.
    DB::transaction(fn () => $writer->lock($staff->id));
    expect(fn () => DB::transaction(fn () => $writer->grant($opening, 10)))->toThrow(LogicException::class, $notLocked);

    // A lock taken in a savepoint that was released is held by its parent until it ends.
    DB::transaction(function () use ($writer, $staff, $opening, $type): void {
        DB::transaction(fn () => $writer->lock($staff->id));
        $writer->grant($opening, 10);
        $writer->adjust($staff->id, $type, 2027, -1.5, 'Opening balance');
    });

    // A write with no days, or days below 0 where they must be more, is refused before the database.
    expect(fn () => DB::transaction(function () use ($writer, $staff, $opening): void {
        $writer->lock($staff->id);
        $writer->carryOut($opening, -2);
    }))->toThrow(InvalidArgumentException::class);

    expect(LeaveLedgerLine::query()->orderBy('days')->get()->map(fn (LeaveLedgerLine $line): array => [$line->kind, $line->days, $line->leave_year])->all())
        ->toBe([[LedgerKind::Adjust, -1.5, 2027], [LedgerKind::Grant, 10.0, 2027]]);
});

it('writes each kind of line with the values of what it is written for', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::setupAdmin($a);
    [$staff, $type, $opening] = ledgerFixture();
    $taken = LeaveRequest::factory()->create(['staff_id' => $staff->id, 'leave_type_id' => $type->id, 'days' => 2, 'leave_year' => 2026, 'from_date' => '2026-12-28', 'to_date' => '2026-12-29']);
    $lapsing = LeaveRequest::factory()->create(['staff_id' => $staff->id, 'leave_type_id' => $type->id, 'days' => 0.5, 'half_day' => true, 'leave_year' => 2026, 'from_date' => '2026-12-30', 'to_date' => '2026-12-30']);
    $writer = app(LeaveLedgerWriter::class);

    DB::transaction(function () use ($writer, $staff, $type, $opening, $taken, $lapsing): void {
        $writer->lock($staff->id);
        $writer->carryOut($opening, 4);
        $writer->lapseAtOpening($opening, 1.5);
        $writer->carryIn($opening, 4);
        $writer->grant($opening, 10);
        $writer->take($taken);
        $writer->lapseRequest($lapsing);
        $writer->adjust($staff->id, $type, 2027, 3, 'Opening balance');
    });

    $rows = LeaveLedgerLine::query()->orderBy('created_at')->orderBy('id')->get()->map(fn (LeaveLedgerLine $line): array => [
        $line->kind->value, $line->leave_year, $line->days, $line->opening_id !== null, $line->leave_request_id, $line->note,
    ])->all();

    expect($rows)->toEqualCanonicalizing([
        ['carry_forward', 2026, -4.0, true, null, null],
        ['lapse', 2026, -1.5, true, null, null],
        ['carry_forward', 2027, 4.0, true, null, null],
        ['grant', 2027, 10.0, true, null, null],
        ['taken', 2026, -2.0, false, $taken->id, null],
        ['lapse', 2026, -0.5, false, $lapsing->id, null],
        ['adjust', 2027, 3.0, false, null, 'Opening balance'],
    ]);
    expect(LeaveLedgerLine::query()->pluck('recorded_by_user_id')->unique()->values()->all())->toBe([$admin->id])
        ->and(LeaveLedgerLine::query()->get()->map(fn (LeaveLedgerLine $line): string => $line->recorded_on->toDateString())->unique()->values()->all())->toBe(['2027-03-15'])
        ->and(LeaveLedgerLine::query()->pluck('staff_id')->unique()->values()->all())->toBe([$staff->id]);

    // A request is taken or lapses once; an opening writes each kind once a year.
    expectViolation(fn () => DB::transaction(function () use ($writer, $staff, $taken): void {
        $writer->lock($staff->id);
        $writer->lapseRequest($taken);
    }), 'leave_ledger_request_once');
    expectViolation(fn () => DB::transaction(function () use ($writer, $staff, $opening): void {
        $writer->lock($staff->id);
        $writer->grant($opening, 1);
    }), 'leave_ledger_opening_once');
});

it('lets the app role neither update nor delete a ledger line', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $line = LeaveLedgerLine::factory()->create();
    $opening = LeaveYearOpening::factory()->create();
    LeaveReturn::factory()->create();

    foreach (['leave_ledger', 'leave_year_openings', 'leave_returns'] as $table) {
        foreach (["update {$table} set updated_at = now()", "delete from {$table}", "truncate {$table}"] as $sql) {
            expect(fn () => DB::transaction(fn () => DB::statement($sql)))->toThrow(QueryException::class, 'permission denied');
        }
    }
    expect(fn () => DB::transaction(fn () => $line->forceFill(['days' => 5])->save()))->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => DB::transaction(fn () => $opening->delete()))->toThrow(QueryException::class, 'permission denied');

    // The owner is refused too, by the insert-only triggers.
    $owner = DB::connection('pgsql_owner');
    foreach (['leave_ledger', 'leave_year_openings', 'leave_returns'] as $table) {
        expect(fn () => $owner->transaction(fn () => $owner->statement("update {$table} set updated_at = now()")))->toThrow(QueryException::class, "{$table}_insert_only");
    }

    expect(LeaveLedgerLine::query()->sole()->days)->toBe(1.0);
});

it('refuses a zero, a 0.3 and a grant with no opening at the database', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    [$staff, $type, $opening] = ledgerFixture();
    $request = LeaveRequest::factory()->create(['staff_id' => $staff->id, 'leave_type_id' => $type->id]);

    // Raw inserts as the app role, past every check of the writer.
    $insert = function (array $values) use ($a, $staff, $type): void {
        $row = [
            'id' => (string) Str::uuid7(), 'school_id' => $a->id, 'staff_id' => $staff->id, 'leave_type_id' => $type->id,
            'leave_year' => 2027, 'kind' => 'adjust', 'days' => 1, 'opening_id' => null, 'leave_request_id' => null,
            'note' => 'A note', 'recorded_on' => '2027-03-15', 'created_at' => now(), 'updated_at' => now(), ...$values,
        ];
        DB::table('leave_ledger')->insert($row);
    };

    expectViolation(fn () => $insert(['days' => 0]), 'leave_ledger_days');
    expectViolation(fn () => $insert(['days' => 0.3]), 'leave_ledger_days');
    expectViolation(fn () => $insert(['kind' => 'grant', 'days' => 5, 'note' => null]), 'leave_ledger_grant');
    expectViolation(fn () => $insert(['kind' => 'grant', 'days' => -5, 'opening_id' => $opening->id, 'note' => null]), 'leave_ledger_grant');
    expectViolation(fn () => $insert(['kind' => 'taken', 'days' => 2, 'leave_request_id' => $request->id, 'note' => null]), 'leave_ledger_taken');
    expectViolation(fn () => $insert(['kind' => 'taken', 'days' => -2, 'note' => null]), 'leave_ledger_taken');
    expectViolation(fn () => $insert(['kind' => 'carry_forward', 'days' => 2, 'note' => null]), 'leave_ledger_carry_forward');
    expectViolation(fn () => $insert(['kind' => 'lapse', 'days' => -2, 'note' => null]), 'leave_ledger_lapse');
    expectViolation(fn () => $insert(['kind' => 'lapse', 'days' => -2, 'opening_id' => $opening->id, 'leave_request_id' => $request->id, 'note' => null]), 'leave_ledger_lapse');
    expectViolation(fn () => $insert(['kind' => 'lapse', 'days' => 2, 'opening_id' => $opening->id, 'note' => null]), 'leave_ledger_lapse');
    expectViolation(fn () => $insert(['note' => null]), 'leave_ledger_adjust');
    expectViolation(fn () => $insert(['opening_id' => $opening->id]), 'leave_ledger_adjust');

    // The edges that pass: a half day each way.
    $insert(['days' => 0.5]);
    $insert(['days' => -0.5]);
    expect(LeaveLedgerLine::query()->sum('days'))->toEqual(0);

    // A request's days and dates, and its status against its decision.
    $requestRow = fn (array $values): array => [
        'id' => (string) Str::uuid7(), 'school_id' => $a->id, 'staff_id' => $staff->id, 'leave_type_id' => $type->id,
        'from_date' => '2027-04-05', 'to_date' => '2027-04-05', 'half_day' => false, 'days' => 1, 'leave_year' => 2027,
        'reason' => 'A reason', 'status' => 'waiting', 'created_at' => now(), 'updated_at' => now(), ...$values,
    ];
    expectViolation(fn () => DB::table('leave_requests')->insert($requestRow(['days' => 0.3])), 'leave_requests_days');
    expectViolation(fn () => DB::table('leave_requests')->insert($requestRow(['to_date' => '2027-04-04'])), 'leave_requests_dates');
    expectViolation(fn () => DB::table('leave_requests')->insert($requestRow(['half_day' => true, 'days' => 1])), 'leave_requests_half_day');
    expectViolation(fn () => DB::table('leave_requests')->insert($requestRow(['status' => 'approved'])), 'leave_requests_status_decision');
    expectViolation(fn () => DB::table('leave_requests')->insert($requestRow(['status' => 'cancelled'])), 'leave_requests_cancelled');
    // Two waiting requests of one person may not share a day; a cancelled one may.
    expectViolation(fn () => DB::table('leave_requests')->insert($requestRow(['from_date' => '2027-03-02', 'to_date' => '2027-03-03'])), 'leave_requests_no_overlap');
    DB::table('leave_requests')->insert($requestRow(['from_date' => '2027-03-02', 'to_date' => '2027-03-03', 'status' => 'cancelled', 'cancelled_at' => now()]));
    expect(LeaveRequest::query()->count())->toBe(2);
});

it('ties a line to the staff member, type and year of its opening or request at the database (L2 review m4)', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    [$staff, $type, $opening] = ledgerFixture();
    $other = Staff::factory()->create();
    $otherType = LeaveType::factory()->create();
    $request = LeaveRequest::factory()->create(['staff_id' => $staff->id, 'leave_type_id' => $type->id, 'leave_year' => 2027]);

    // Raw inserts as the app role, past every check of the writer.
    $insert = function (array $values) use ($a, $staff, $type): void {
        DB::table('leave_ledger')->insert([
            'id' => (string) Str::uuid7(), 'school_id' => $a->id, 'staff_id' => $staff->id, 'leave_type_id' => $type->id,
            'leave_year' => 2027, 'note' => null, 'recorded_on' => '2027-03-15', 'created_at' => now(), 'updated_at' => now(), ...$values,
        ]);
    };
    $grant = ['kind' => 'grant', 'days' => 5, 'opening_id' => $opening->id];
    $taken = ['kind' => 'taken', 'days' => -1, 'leave_request_id' => $request->id];

    expectViolation(fn () => $insert([...$grant, 'staff_id' => $other->id]), 'leave_ledger_opening_source_foreign');
    expectViolation(fn () => $insert([...$grant, 'leave_type_id' => $otherType->id]), 'leave_ledger_opening_source_foreign');
    expectViolation(fn () => $insert([...$taken, 'staff_id' => $other->id]), 'leave_ledger_request_source_foreign');
    expectViolation(fn () => $insert([...$taken, 'leave_type_id' => $otherType->id]), 'leave_ledger_request_source_foreign');
    expectViolation(fn () => $insert([...$taken, 'leave_year' => 2028]), 'leave_ledger_request_source_foreign');

    // Matching its source, each goes in; an opening's carry out sits in the year before it (ruling T170).
    $insert($grant);
    $insert(['kind' => 'carry_forward', 'days' => -2, 'opening_id' => $opening->id, 'leave_year' => 2026]);
    $insert($taken);
    expect(LeaveLedgerLine::query()->count())->toBe(3);
});
