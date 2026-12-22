<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\CancelCharge;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\Actions\VoidRefund;
use App\Modules\Fees\Documents\StatementPdf;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Queries\Statement;
use App\Modules\Fees\Queries\StatementRow;
use App\Modules\Fees\Queries\StudentStatement;
use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Reporting\PdfRenderer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\ActsInSchool;
use Tests\Support\DepositReleases;
use Tests\Support\FeeCancellations;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\FeeRefunds;
use Tests\Support\Periods;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * The statement's rows as [day, kind, debit, credit, balance] (amounts formatted).
 *
 * @return list<array{string, string, string, string, string}>
 */
function stRows(Statement $statement): array
{
    return array_map(fn (StatementRow $row): array => [$row->on->toDateString(), $row->kind, $row->debit->format(), $row->credit->format(), $row->balance->format()], $statement->rows);
}

/** What the books say $studentId owes less what they hold in advance, as of $asOf. */
function stLedger(string $studentId, ?string $asOf = null): Money
{
    $balances = app(PartyBalances::class);
    $day = $asOf === null ? null : CarbonImmutable::parse($asOf);

    return $balances->balance('fees.receivable', PartyKind::Student, $studentId, $day)->minusAllowingNegative($balances->balance('fees.advance', PartyKind::Student, $studentId, $day));
}

it('the statement\'s closing balance equals the party balance', function (): void {
    ['school' => $school, 'pema' => $pema, 'accountant' => $accountant] = FeePayments::school();
    $student = Student::query()->findOrFail($pema->student_id);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);

    // March charged (1 March); Nu. 30,000 paid on 12 March: March's Nu. 14,000 and Nu. 16,000 in advance, which
    // April's charge takes on 1 April (P8). April is closed; then the payment is voided: its own journal is reversed
    // on 12 March (that month still open) and April's advance-applied journal on today's date. The books then hold
    // the advance at Nu. -14,000 from 1 April to 14 November (the accountant's question, C9): the statement shows the
    // student's position truthfully every day, and ties to the books every day.
    $payment = FeePayments::record([[$pema->student_id, 30_000]]);
    FeeDues::generate($pema, '2026-04-01');
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-04-01')->sole());
    ActsInSchool::signedIn($school, $principal);
    app(VoidPayment::class)->handle($payment, 'The transfer was for another school');
    ActsInSchool::signedIn($school, $accountant);

    $statement = StudentStatement::for($student, null, null);
    expect(stRows($statement))->toBe([
        ['2026-03-01', 'charge', 'Nu. 14,000.00', 'Nu. 0.00', 'Nu. 14,000.00'],
        ['2026-03-12', 'payment', 'Nu. 0.00', 'Nu. 30,000.00', '-Nu. 16,000.00'],
        ['2026-03-12', 'payment_voided', 'Nu. 30,000.00', 'Nu. 0.00', 'Nu. 14,000.00'],
        ['2026-04-01', 'charge', 'Nu. 14,000.00', 'Nu. 0.00', 'Nu. 28,000.00'],
    ])
        ->and($statement->opening->format())->toBe('Nu. 0.00')
        ->and($statement->closing->format())->toBe('Nu. 28,000.00')
        ->and($statement->ledger->format())->toBe('Nu. 28,000.00')
        ->and($statement->difference->isZero())->toBeTrue();

    // As of a day in between, the books' advance is negative: shown as it is, and the tie-out is exact.
    $april = StudentStatement::for($student, null, CarbonImmutable::parse('2026-04-30'));
    expect($april->receivable->format())->toBe('Nu. 14,000.00')
        ->and($april->advance->format())->toBe('-Nu. 14,000.00')
        ->and($april->closing->format())->toBe('Nu. 28,000.00')
        ->and($april->difference->isZero())->toBeTrue();

    // Every day around each journal, and a day in each month between, the statement to that day ties to the books
    // as of it.
    $days = [];
    foreach (['2026-02-27', '2026-03-10', '2026-03-31', '2026-11-13'] as $start) {
        for ($day = CarbonImmutable::parse($start); $day->lessThanOrEqualTo(CarbonImmutable::parse($start)->addDays(3)); $day = $day->addDay()) {
            $days[] = $day;
        }
    }
    for ($month = 5; $month <= 10; $month++) {
        $days[] = CarbonImmutable::create(2026, $month, 15);
    }
    /** @var list<CarbonImmutable> $days */
    foreach ($days as $day) {
        $to = StudentStatement::for($student, null, $day);
        expect($to->closing->chhetrum)->toBe(stLedger($student->id, $day->toDateString())->chhetrum, $day->toDateString())
            ->and($to->difference->isZero())->toBeTrue();
    }

    // A period: the balance brought forward, the rows inside it, and the same closing line.
    $period = StudentStatement::for($student, CarbonImmutable::parse('2026-03-12'), CarbonImmutable::parse('2026-03-31'));
    expect($period->opening->format())->toBe('Nu. 14,000.00')
        ->and(array_column(stRows($period), 1))->toBe(['payment', 'payment_voided'])
        ->and($period->closing->format())->toBe('Nu. 14,000.00')
        ->and($period->difference->isZero())->toBeTrue();
});

it('lists concessions, cancellations, write-offs, reversals and refunds, and only a paid refund moves the balance', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema, 'line' => $line] = FeeRefunds::school();
    $student = Student::query()->findOrFail($pema->student_id);

    // Nu. 20,000 paid on 12 March: Nu. 6,000 in advance, Nu. 6,000 of it refunded (paid today), then that refund
    // voided (its journal reversed today); a second refund asked for and waiting holds Nu. 2,000 of the advance.
    $refund = FeeRefunds::paid($school, $line, $principal, $accountant);
    app(VoidRefund::class)->handle($refund, 'Paid to the wrong account');
    FeeRefunds::request($line->refresh(), 2_000);
    // November charged, and its cancellation approved by the principal.
    FeeDues::generate($pema, '2026-11-01');
    $november = FeeCharge::query()->where('enrolment_id', $pema->id)->where('covers_from', '2026-11-01')->sole();
    $request = app(CancelCharge::class)->handle($november, null, null, 'Charged by mistake');
    expect($request)->toBeInstanceOf(FeeAdjustmentRequest::class);
    FeeCancellations::approve($school, FeeAdjustmentRequest::query()->findOrFail($request->id), $principal, $accountant);

    // (Generation charged April to November and applied the Nu. 4,000 not asked back to a charge, and the cancellation
    // released it again: a P8 and a P9, which move nothing between the student and the school, so they are no rows.)
    $statement = StudentStatement::for($student, null, null);
    $rows = stRows($statement);
    expect(array_count_values(array_column($rows, 1)))->toBe(['charge' => 9, 'payment' => 1, 'cancellation' => 1, 'refund_paid' => 1, 'refund_voided' => 1, 'refund_held' => 1])
        ->and(array_slice($rows, -4))->toBe([
            ['2026-11-15', 'cancellation', 'Nu. 0.00', 'Nu. 14,000.00', 'Nu. 92,000.00'],
            ['2026-11-15', 'refund_paid', 'Nu. 6,000.00', 'Nu. 0.00', 'Nu. 98,000.00'],
            ['2026-11-15', 'refund_voided', 'Nu. 0.00', 'Nu. 6,000.00', 'Nu. 92,000.00'],
            ['2026-11-15', 'refund_held', 'Nu. 0.00', 'Nu. 0.00', 'Nu. 92,000.00'],
        ])
        ->and($statement->rows[count($statement->rows) - 1]->memo)->toBeTrue()
        ->and($statement->rows[count($statement->rows) - 1]->description)->toContain('Nu. 2,000.00')
        ->and($statement->closing->format())->toBe('Nu. 92,000.00')
        ->and($statement->difference->isZero())->toBeTrue()
        // The books hold Nu. 6,000 in advance; Nu. 2,000 of it is asked back, so Nu. 4,000 is the student's to use
        // (carry 1: both figures, the second shown when it differs).
        ->and($statement->advance->format())->toBe('Nu. 6,000.00')
        ->and($statement->usableAdvance?->format())->toBe('Nu. 4,000.00');
});

it('reads only the student\'s own rows, in a few statements whatever the history', function (): void {
    ['section' => $section, 'pema' => $pema] = FeePayments::school();
    $student = Student::query()->findOrFail($pema->student_id);
    $other = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($other, '2026-06-01');
    FeePayments::record([[$other->student_id, 50_000]], ref: 'MB-2002');

    $count = function () use ($student): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        StudentStatement::for($student, null, null);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    FeePayments::record([[$pema->student_id, 30_000]], ref: 'MB-3003');
    $before = $count();
    FeeDues::generate($pema, '2026-09-01');
    FeePayments::record([[$pema->student_id, 10_000]], ref: 'MB-3004');

    $statement = StudentStatement::for($student, null, null);
    expect($count())->toBe($before)
        ->and(count(array_filter($statement->rows, fn (StatementRow $row): bool => $row->kind === 'charge')))->toBe(7)
        ->and($statement->difference->isZero())->toBeTrue();
});

it('prints the statement with its tie-out line', function (): void {
    ['pema' => $pema] = FeePayments::school();
    FeePayments::record([[$pema->student_id, 20_000]]);
    $student = Student::query()->findOrFail($pema->student_id);
    $contents = app(StatementPdf::class)->contents(StudentStatement::for($student, null, null));

    expect($contents['closing'])->toBe('-Nu. 6,000.00')
        ->and($contents['ledger'])->toBe('-Nu. 6,000.00')
        ->and($contents['difference'])->toBe('Nu. 0.00')
        ->and($contents['ties'])->toBeTrue()
        ->and($contents['advance'])->toBe('Nu. 6,000.00')
        ->and(array_map(fn (array $row): string => $row['description'], $contents['rows']))->toBe(['Tuition, March 2026', __('fees.statement.row.payment', ['receipt' => FeePayment::query()->sole()->receipt_no])])
        ->and(app(StatementPdf::class)->render($student))->toStartWith('%PDF');
});

it('stops at today with no last day, and to a past day shows the books\' advance alone (C12 review M3, M9)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema, 'line' => $line] = FeeRefunds::school();
    $student = Student::query()->findOrFail($pema->student_id);
    FeeRefunds::request($line, 2_000);
    // December charged ahead, dated 1 December: not on a statement to today.
    FeeDues::generate($pema, '2026-12-01');

    $now = StudentStatement::for($student, null, null);
    expect($now->to->toDateString())->toBe('2026-11-15')
        ->and(array_filter($now->rows, fn (StatementRow $row): bool => $row->on->toDateString() > '2026-11-15'))->toBe([])
        ->and($now->difference->isZero())->toBeTrue()
        ->and($now->usableAdvance?->format())->toBe('Nu. 4,000.00');

    // To a past day: the books' advance, no line of what was free to use then (refunds are read as they stand today).
    $past = StudentStatement::for($student, null, CarbonImmutable::parse('2026-10-31'));
    expect($past->refundsHeld)->toBeNull()
        ->and($past->usableAdvance)->toBeNull()
        ->and(app(StatementPdf::class)->contents($past)['usable'])->toBeNull()
        ->and($past->difference->isZero())->toBeTrue();
});

it('dates a void the day voided, and warns, when the books give no reversal day for it (C12 review N2)', function (): void {
    ['school' => $school, 'pema' => $pema, 'accountant' => $accountant] = FeePayments::school();
    $student = Student::query()->findOrFail($pema->student_id);
    $payment = FeePayments::record([[$pema->student_id, 14_000]]);
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    app(VoidPayment::class)->handle($payment, 'The transfer was for another school');
    ActsInSchool::signedIn($school, $accountant);

    // The books as if the void's reversal journal were missing: no entry day for it (built directly; no Action can).
    $books = app(SourceJournals::class);
    app()->instance(SourceJournals::class, new class($books) implements SourceJournals
    {
        public function __construct(private SourceJournals $books) {}

        public function counts(string $sourceType): array
        {
            return $this->books->counts($sourceType);
        }

        public function journals(string $sourceType, array $sourceIds, string $sourceEvent): array
        {
            return [];
        }

        public function journal(string $sourceType, string $sourceId, string $sourceEvent): ?JournalRef
        {
            return $this->books->journal($sourceType, $sourceId, $sourceEvent);
        }
    });
    $log = Log::spy();

    $statement = StudentStatement::for($student, null, null);

    expect(stRows($statement))->toBe([
        ['2026-03-01', 'charge', 'Nu. 14,000.00', 'Nu. 0.00', 'Nu. 14,000.00'],
        ['2026-03-12', 'payment', 'Nu. 0.00', 'Nu. 14,000.00', 'Nu. 0.00'],
        ['2026-11-15', 'payment_voided', 'Nu. 14,000.00', 'Nu. 0.00', 'Nu. 14,000.00'],
    ]);
    $log->shouldHaveReceived('warning')->once()->with(
        'The fee statement found no reversal journal for a void; it is dated the day voided, and the tie-out will differ.',
        ['source_type' => 'fees.payment', 'source_id' => $payment->id],
    );
});

it('prints "Security deposit held: Nu. 12,500" under the totals of the fee statement, outside the balance', function (): void {
    ['student' => $studentId] = DepositReleases::school();
    $student = Student::query()->findOrFail($studentId);
    $contents = app(StatementPdf::class)->contents(StudentStatement::for($student, null, null));

    // She owes Nu. 12,500 of March: the deposit is not in the balance, nor in the tie-out.
    expect($contents['deposit'])->toBe(__('fees.statement.deposit', ['amount' => 'Nu. 12,500.00']))
        ->and($contents['closing'])->toBe('Nu. 12,500.00')
        ->and($contents['ledger'])->toBe('Nu. 12,500.00')
        ->and($contents['difference'])->toBe('Nu. 0.00')
        ->and(app(PdfRenderer::class)->html(StatementPdf::VIEW, $contents))->toContain('Security deposit held: Nu. 12,500.00');

    // To a day before it was received, and for a student with none: no line.
    expect(app(StatementPdf::class)->contents(StudentStatement::for($student, null, CarbonImmutable::parse('2026-03-11')))['deposit'])->toBeNull();
    ['pema' => $other] = FeePayments::school();
    expect(app(StatementPdf::class)->contents(StudentStatement::for(Student::query()->findOrFail($other->student_id), null, null))['deposit'])->toBeNull();
});
