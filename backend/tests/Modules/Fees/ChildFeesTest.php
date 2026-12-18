<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\CancelCharge;
use App\Modules\Fees\Actions\CreateFeeCalendar;
use App\Modules\Fees\Actions\RecordOpeningArrears;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Queries\ChildFees;
use App\Modules\Fees\Queries\FeeStatus;
use App\Modules\Fees\Queries\FeeStatusFilter;
use App\Modules\Fees\Queries\FeeStatusRow;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeCancellations;
use Tests\Support\FeeDues;
use Tests\Support\FeePayments;

/*
 * A parent's view of one child's fees (ChildFees, P7): this year's charges and any earlier one still owed, each with
 * what is charged (less cancellations), paid and owed and its status word; the figures summed, with the usable advance.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * An earlier year's charge to $studentId: their opening arrears (posted as the old books' figure) on an enrolment in
 * the 2025 year, closed, $ngultrum due on $dueOn.
 */
function cfEarlierCharge(string $studentId, int $ngultrum, string $dueOn, string $description): FeeCharge
{
    $year = AcademicYear::factory()->closed()->create(['name' => '2025', 'starts_on' => '2025-03-01', 'ends_on' => '2025-12-15']);
    $current = Enrolment::query()->where('student_id', $studentId)->firstOrFail();
    app(CreateFeeCalendar::class)->handle($year, null);
    $enrolment = Enrolment::factory()->create([
        'student_id' => $studentId, 'academic_year_id' => $year->id, 'class_id' => $current->class_id, 'status' => EnrolmentStatus::Completed, 'left_on' => '2025-12-15',
    ]);

    return app(RecordOpeningArrears::class)->handle($studentId, $enrolment->id, Money::ngultrum($ngultrum), CarbonImmutable::parse($dueOn), $description);
}

/**
 * The dues as [due day, description, amount, paid, owed, status], amounts in plain ngultrum.
 *
 * @return list<array{string, string, string, string, string, string}>
 */
function cfDues(Student $student, string $today = '2026-11-15'): array
{
    return array_map(fn (array $due): array => [
        $due['due_on']->toDateString(), $due['description'], $due['amount']->formatPlain(), $due['paid']->formatPlain(), $due['owed']->formatPlain(), $due['status'],
    ], ChildFees::dues($student, CarbonImmutable::parse($today)));
}

/** @return array{owed: string, overdue: string, paid: string, advance: string} */
function cfSummary(Student $student, string $today = '2026-11-15'): array
{
    return array_map(fn (Money $money): string => $money->formatPlain(), ChildFees::summary($student, CarbonImmutable::parse($today)));
}

it('lists this year\'s dues and an earlier year\'s unpaid charge, oldest due first, with paid, owed and status', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $student = Student::query()->findOrFail($pema->student_id);
    FeeDues::generate($pema, '2026-11-01');
    $arrears = cfEarlierCharge($student->id, 3_000, '2025-05-10', 'Owed in the old books');

    // Still owed: the earlier year's charge comes first, then this year's, by due day.
    $dues = cfDues($student);
    $days = array_column(array_slice($dues, 1), 0);
    $sorted = $days;
    sort($sorted);
    expect($dues)->toHaveCount(10)
        ->and($dues[0])->toBe(['2025-05-10', 'Owed in the old books', '3000.00', '0.00', '3000.00', 'overdue'])
        ->and($days)->toBe($sorted)
        ->and($days[0])->toBe('2026-03-10')
        ->and(ChildFees::dues($student, CarbonImmutable::parse('2026-11-15'))[0]['charge_id'])->toBe($arrears->id)
        ->and(ChildFees::dues($student, CarbonImmutable::parse('2026-11-15'))[1]['head'])->toBe(FeeDues::head('TUI')->name);

    // Nu. 20,000, oldest due first: the arrears, March, and Nu. 3,000 of the next due. The earlier charge, paid, is
    // left out.
    FeePayments::record([[$student->id, 20_000]], on: '2026-11-12', ref: 'MB-3001');
    $dues = cfDues($student);

    expect($dues)->toHaveCount(9)
        ->and($dues[0])->toBe(['2026-03-10', $dues[0][1], '14000.00', '14000.00', '0.00', 'paid'])
        ->and(array_slice($dues[1], 2))->toBe(['14000.00', '3000.00', '11000.00', 'overdue'])
        ->and(array_slice($dues[8], 2))->toBe(['14000.00', '0.00', '14000.00', 'overdue'])
        ->and(cfSummary($student))->toBe(['owed' => '109000.00', 'overdue' => '109000.00', 'paid' => '17000.00', 'advance' => '0.00'])
        // On the part-paid charge's own due day nothing is late yet: it is part paid, not overdue.
        ->and(cfDues($student, $dues[1][0])[1][5])->toBe('part_paid')
        ->and(cfSummary($student, $dues[1][0])['overdue'])->toBe('0.00');
});

it('counts a charge overdue only after its due day and the grace days', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $student = Student::query()->findOrFail($pema->student_id);
    app(SaveSetting::class)->handle('fees.grace_days', 3);

    // March is due on 10 March: with 3 grace days it is due through 13 March, whatever the hour, and overdue from 14.
    expect(cfDues($student, '2026-03-09 23:59:00')[0][5])->toBe('due')
        ->and(cfDues($student, '2026-03-13 23:59:00')[0][5])->toBe('due')
        ->and(cfSummary($student, '2026-03-13 23:59:00')['overdue'])->toBe('0.00')
        ->and(cfDues($student, '2026-03-14 00:00:00')[0][5])->toBe('overdue')
        ->and(cfSummary($student, '2026-03-14 00:00:00')['overdue'])->toBe('14000.00');

    // Paid in part and not yet late: part paid; once late, overdue wins.
    FeePayments::record([[$student->id, 4_000]]);
    expect(cfDues($student, '2026-03-12')[0][5])->toBe('part_paid')
        ->and(cfDues($student, '2026-03-14')[0][5])->toBe('overdue')
        ->and(cfSummary($student, '2026-03-14'))->toBe(['owed' => '10000.00', 'overdue' => '10000.00', 'paid' => '4000.00', 'advance' => '0.00']);
});

it('leaves out a charge cancelled in full and shows a part-cancelled one at what is left', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    $student = Student::query()->findOrFail($pema->student_id);
    // Issued today and unpaid: cancelled at once.
    FeeDues::generate($pema, '2026-11-15');
    app(CancelCharge::class)->handle(FeeCancellations::chargeFor($pema, '2026-10-01'), null, null, 'Charged in error');
    app(CancelCharge::class)->handle(FeeCancellations::chargeFor($pema, '2026-11-01'), Money::ngultrum(5_000), null, 'Overcharged');

    $dues = cfDues($student);

    expect(array_column($dues, 0))->not->toContain('2026-10-10')
        ->and($dues)->toHaveCount(8)
        ->and(array_slice($dues[7], 0, 1))->toBe(['2026-11-25'])
        ->and(array_slice($dues[7], 2))->toBe(['9000.00', '0.00', '9000.00', 'due'])
        ->and(cfSummary($student)['owed'])->toBe('107000.00');
});

it('agrees with the web fee status row for the child over the same year', function (): void {
    ['pema' => $pema, 'section' => $section] = FeePayments::school();
    $student = Student::query()->findOrFail($pema->student_id);
    FeeDues::generate($pema, '2026-11-01');
    FeePayments::record([[$student->id, 50_000]], on: '2026-11-12', ref: 'MB-3002');
    app(SaveSetting::class)->handle('fees.grace_days', 2);

    $table = FeeStatus::table(new FeeStatusFilter($section->academic_year_id, $section->class_id, $section->id));
    $row = collect($table->rows)->first(fn (FeeStatusRow $row): bool => $row->id === $student->id);
    $summary = ChildFees::summary($student, CarbonImmutable::parse('2026-11-15'));

    expect($row)->toBeInstanceOf(FeeStatusRow::class)
        ->and($summary['owed']->formatPlain())->toBe($row?->outstanding->formatPlain())
        ->and($summary['overdue']->formatPlain())->toBe($row?->overdue->formatPlain())
        ->and($summary['paid']->formatPlain())->toBe($row?->paid->formatPlain())
        ->and($summary['advance']->formatPlain())->toBe($row?->usableAdvance->formatPlain())
        ->and($summary['owed']->formatPlain())->toBe('76000.00');
});

it('reports usable advance after a payment larger than what was owed', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $student = Student::query()->findOrFail($pema->student_id);

    // March is Nu. 14,000: Nu. 6,000 more is held in advance, and March is paid.
    FeePayments::record([[$student->id, 20_000]]);

    expect(cfSummary($student))->toBe(['owed' => '0.00', 'overdue' => '0.00', 'paid' => '14000.00', 'advance' => '6000.00'])
        ->and(cfDues($student))->toBe([['2026-03-10', FeeCharge::query()->sole()->description, '14000.00', '14000.00', '0.00', 'paid']]);
});
