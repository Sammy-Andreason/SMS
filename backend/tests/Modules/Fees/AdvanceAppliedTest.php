<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ApplyAdvance;
use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\RejectRefund;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Posting\AdvanceApplied;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\People\Models\Enrolment;
use App\Platform\Authorization\Role;
use App\Platform\Database\NotInTransaction;
use App\Platform\Database\Transactions;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\FeeRefunds;
use Tests\Support\LockOrder;

/*
 * Advance applied (design 3.8, 4.4 P8; D16): money a student holds in advance is used automatically for the next
 * charge, the oldest payment's first, each allocation posted (advance against receivable) on the day it is applied.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * The advance allocations made after receipt, as [charge's description, line's payment receipt, amount, allocated on,
 * by user], in the order made.
 *
 * @return list<array{string, string, string, string, string}>
 */
function aaApplied(): array
{
    return array_values(FeeAllocation::query()->where('at_receipt', false)->with(['charge', 'line.payment'])->orderBy('id')->get()
        ->map(fn (FeeAllocation $a): array => [$a->charge->description, $a->line->payment->receipt_no, $a->amount->format(), $a->allocated_on->toDateString(), $a->by_user_id])->all());
}

/**
 * An allocation's P8 journal as [account code, debit, credit, student, entry date].
 *
 * @return list<array{string, string, string, string|null, string}>
 */
function aaJournal(FeeAllocation $allocation): array
{
    $journal = app(SourceJournals::class)->journal(AdvanceApplied::SOURCE_TYPE, $allocation->id, AdvanceApplied::EVENT);

    return array_values(JournalLine::query()->where('journal_id', $journal?->id)->with(['account:id,code', 'journal:id,entry_date'])->orderBy('line_no')->get()
        ->map(fn (JournalLine $line): array => [$line->account->code ?? '', $line->debit_amount->format(), $line->credit_amount->format(), $line->party_id, $line->journal?->entry_date->toDateString() ?? ''])->all());
}

/**
 * What is still owed on each of the student's charges, in the order due.
 *
 * @return list<string>
 */
function aaOwed(Enrolment $enrolment): array
{
    $charges = FeeCharge::query()->where('student_id', $enrolment->student_id)->orderBy('due_on')->orderBy('id')->get();
    $owed = Outstanding::of($charges);

    return array_values($charges->map(fn (FeeCharge $charge): string => $owed[$charge->id]->format())->all());
}

it('advance is applied to the next charge', function (): void {
    ['pema' => $pema, 'accountant' => $accountant] = FeePayments::school();
    // Nu. 20,000 for March's Nu. 14,000: Nu. 6,000 held in advance.
    $payment = FeePayments::record([[$pema->student_id, 20_000]]);

    // April's tuition is charged on 1 April, and the advance goes on it at once (D16): Nu. 8,000 left to pay.
    $result = FeeDues::generate($pema, '2026-04-01');

    expect($result->charges)->toBe(1)
        ->and(aaOwed($pema))->toBe(['Nu. 0.00', 'Nu. 8,000.00'])
        ->and(Outstanding::advancePerStudent())->toBe([])
        // One allocation after receipt, dated the day applied, by the clerk who recorded the money (a job has nobody).
        ->and(aaApplied())->toBe([['Tuition, April 2026', $payment->receipt_no, 'Nu. 6,000.00', '2026-04-01', $accountant->id]])
        // P8: advance debited, receivable credited, for Pema, on 1 April.
        ->and(aaJournal(FeeAllocation::query()->where('at_receipt', false)->sole()))->toBe([
            ['2100', 'Nu. 6,000.00', 'Nu. 0.00', $pema->student_id, '2026-04-01'],
            ['1200', 'Nu. 0.00', 'Nu. 6,000.00', $pema->student_id, '2026-04-01'],
        ])
        ->and(app(PartyBalances::class)->balance('fees.advance', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 0.00')
        ->and(app(PartyBalances::class)->balance('fees.receivable', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 8,000.00');

    // Run again, nothing more: no new charge, so nothing applied twice.
    expect(FeeDues::generate($pema, '2026-04-01')->charges)->toBe(0)
        ->and(FeeAllocation::query()->where('at_receipt', false)->count())->toBe(1);
});

it('applies advance oldest payment first and posts advance against receivable', function (): void {
    ['pema' => $pema, 'section' => $section] = FeePayments::school();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-03-01');
    // A payment of a later day recorded first: Nu. 24,000 on 20 March settles Pema's March and holds Nu. 10,000.
    // Then one of 12 March for both children: Pema's March is paid, so her Nu. 6,000 is all advance; Karma's
    // Nu. 14,000 settles her March.
    $later = FeePayments::record([[$pema->student_id, 24_000]], on: '2026-03-20', ref: 'MB-2001');
    $earlier = FeePayments::record([[$pema->student_id, 6_000], [$karma->student_id, 14_000]], on: '2026-03-12', ref: 'MB-2002');
    expect(Outstanding::advancePerStudent())->toEqual([$pema->student_id => Money::ngultrum(16_000)]);

    // April's Nu. 14,000: the 12 March money first (its Nu. 6,000), then Nu. 8,000 of the 20 March money.
    FeeDues::generate($pema, '2026-04-01');
    expect(aaApplied())->toBe([
        ['Tuition, April 2026', $earlier->receipt_no, 'Nu. 6,000.00', '2026-04-01', $earlier->recorded_by_user_id],
        ['Tuition, April 2026', $later->receipt_no, 'Nu. 8,000.00', '2026-04-01', $later->recorded_by_user_id],
    ])
        ->and(aaOwed($pema))->toBe(['Nu. 0.00', 'Nu. 0.00'])
        ->and(Outstanding::advancePerStudent())->toEqual([$pema->student_id => Money::ngultrum(2_000)])
        // Karma's own run uses nothing of Pema's advance: she holds none.
        ->and(FeeDues::generate($karma, '2026-04-01')->charges)->toBe(1)
        ->and(aaOwed($karma))->toBe(['Nu. 0.00', 'Nu. 14,000.00']);

    // Each allocation its own P8 journal, advance against receivable for Pema.
    $journals = FeeAllocation::query()->where('at_receipt', false)->orderBy('id')->get()->map(fn (FeeAllocation $a): array => aaJournal($a))->all();
    expect($journals)->toBe([
        [['2100', 'Nu. 6,000.00', 'Nu. 0.00', $pema->student_id, '2026-04-01'], ['1200', 'Nu. 0.00', 'Nu. 6,000.00', $pema->student_id, '2026-04-01']],
        [['2100', 'Nu. 8,000.00', 'Nu. 0.00', $pema->student_id, '2026-04-01'], ['1200', 'Nu. 0.00', 'Nu. 8,000.00', $pema->student_id, '2026-04-01']],
    ]);
});

it('applies only money in the books by the day, to charges issued by then, and never a voided payment\'s', function (): void {
    ['pema' => $pema] = FeePayments::school();
    FeeDues::generate($pema, '2026-04-01');
    $april = FeeCharge::query()->where('description', 'Tuition, April 2026')->sole();
    $march = FeeCharge::query()->where('description', 'Tuition, March 2026')->sole();

    // 12 March: the clerk puts Nu. 14,000 on March only and keeps Nu. 6,000 in advance, though April is open.
    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(20_000), [['chargeId' => $march->id, 'amount' => Money::ngultrum(14_000)]])]);
    // 2 April: Nu. 3,000 more, all advance by the clerk's (empty) split.
    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(3_000), [])], on: '2026-04-02', ref: 'MB-1002');
    $apply = fn (string $on): int => app(ApplyAdvance::class)->handle($pema->student_id, CarbonImmutable::parse($on));

    // As of 31 March April is not issued yet: nothing. As of 1 April the March money goes on it, not the 2 April money.
    expect($apply('2026-03-31'))->toBe(0)
        ->and($apply('2026-04-01'))->toBe(1)
        ->and(Outstanding::of([$april])[$april->id]->format())->toBe('Nu. 8,000.00')
        ->and(Outstanding::advancePerStudent())->toEqual([$pema->student_id => Money::ngultrum(3_000)])
        // Again as of 1 April: nothing more is in the books by then.
        ->and($apply('2026-04-01'))->toBe(0);

    // A voided payment's money is not advance to use.
    app(VoidPayment::class)->handle(FeePayment::query()->where('received_on', '2026-04-02')->sole(), 'Entered twice');
    expect($apply('2026-04-02'))->toBe(0)
        ->and(Outstanding::of([$april])[$april->id]->format())->toBe('Nu. 8,000.00');
});

it('applies advance in a closed month only to be refused, and with nothing to apply asks nothing of the books', function (): void {
    ['pema' => $pema] = FeePayments::school();
    FeeDues::generate($pema, '2026-04-01');
    $march = FeeCharge::query()->where('description', 'Tuition, March 2026')->sole();
    $apply = fn (string $on): int => app(ApplyAdvance::class)->handle($pema->student_id, CarbonImmutable::parse($on));
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2026-04-01')->sole());

    // Nothing held: nothing to do, even in a closed month.
    expect($apply('2026-04-10'))->toBe(0);

    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(20_000), [['chargeId' => $march->id, 'amount' => Money::ngultrum(14_000)]])]);
    expect(refusedWith(fn () => $apply('2026-04-10')))->toBe('entry_date|ledger.period_closed')
        ->and(FeeAllocation::query()->where('at_receipt', false)->count())->toBe(0)
        // On a day of an open month it applies.
        ->and($apply('2026-05-01'))->toBe(1);
});

it('a dues run that applies advance locks the payments after the calendar and before the month', function (): void {
    ['pema' => $pema] = FeePayments::school();
    FeePayments::record([[$pema->student_id, 20_000]]);
    $locks = LockOrder::record(fn () => FeeDues::generate($pema, '2026-04-01'));

    // Design 5.5: step 4, the calendar, step 6 (the payments whose lines it allocates from), then step 7.
    expect($locks)->toBe(['students key share', 'enrolments share', 'fee_enrolments update', 'fee_plan_instalments share', 'fee_payments update', 'fiscal_periods share'])
        ->and(FeeAllocation::query()->where('at_receipt', false)->count())->toBe(1);
});

it('applies advance on its own in the plan\'s lock order: student, fee enrolments, payments, month', function (): void {
    ['pema' => $pema] = FeePayments::school();
    FeeDues::generate($pema, '2026-04-01');
    $march = FeeCharge::query()->where('description', 'Tuition, March 2026')->sole();
    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(20_000), [['chargeId' => $march->id, 'amount' => Money::ngultrum(14_000)]])]);

    $locks = LockOrder::record(fn () => app(ApplyAdvance::class)->handle($pema->student_id, CarbonImmutable::parse('2026-04-01')));

    // Design 5.5: step 0, step 4, step 6 (the payments whose lines it allocates from), then step 7.
    expect($locks)->toBe(['students key share', 'fee_enrolments update', 'fee_payments update', 'fiscal_periods share'])
        ->and(FeeAllocation::query()->where('at_receipt', false)->count())->toBe(1);
});

it('with advance held and nothing open asks nothing of the books, even in a closed month', function (): void {
    ['pema' => $pema] = FeePayments::school();
    // Nu. 20,000 for March's Nu. 14,000: Nu. 6,000 held, and nothing else owed.
    FeePayments::record([[$pema->student_id, 20_000]]);
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2026-04-01')->sole());

    expect(app(ApplyAdvance::class)->handle($pema->student_id, CarbonImmutable::parse('2026-04-10')))->toBe(0)
        ->and(Outstanding::advancePerStudent())->toEqual([$pema->student_id => Money::ngultrum(6_000)]);
});

it('applies the locked part only inside a transaction', function (): void {
    ['pema' => $pema] = FeePayments::school();

    // Outside one, an allocation would commit on its own before its journal is refused.
    expect(fn () => app(ApplyAdvance::class)->applyLocked($pema->student_id, CarbonImmutable::parse('2026-04-01'), []))
        ->toThrow(NotInTransaction::class, 'ApplyAdvance::applyLocked()');
});

it('reads one student\'s advance and charges without summing the whole school, and the held lines once a run', function (): void {
    ['pema' => $pema, 'section' => $section] = FeePayments::school();
    // Another student with money and charges of her own: none of it is read for Pema.
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-03-01');
    FeePayments::record([[$karma->student_id, 20_000]], ref: 'MB-1002');
    FeePayments::record([[$pema->student_id, 20_000]]);
    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    FeeDues::generate($pema, '2026-04-01');

    // Every sum of allocations or adjustments is over the student's own lines or charges.
    $all = implode("\n", $sql);
    $sums = preg_match_all('/group by "fee_(allocations|charge_adjustments)"\."fee_(payment_line|charge)_id"/', $all);
    $filtered = preg_match_all('/"fee_(allocations|charge_adjustments)"\."fee_(payment_line|charge)_id" in \(select "id" from "fee_(payment_lines|charges)" where "student_id"/', $all);
    expect($sums)->toBeGreaterThan(0)
        ->and($filtered)->toBe($sums)
        // The held lines read once, before the payments are locked, and used under the locks.
        ->and(count(array_filter($sql, fn (string $statement): bool => str_contains($statement, 'as held'))))->toBe(1)
        ->and(aaApplied())->toHaveCount(1);
});

/**
 * $students each charged March and paid Nu. 28,000 on one payment: Nu. 14,000 each in advance, all of it asked back
 * (so April's dues run applies none), then the refunds rejected: advance and an open April charge each, for
 * ApplyAdvance to use (C11). Returns the payment.
 *
 * @param  list<Enrolment>  $students
 */
function aaHeldBack(School $school, array $students, User $principal, User $back): FeePayment
{
    ActsInSchool::signedIn($school, $back);
    foreach ($students as $enrolment) {
        FeeDues::generate($enrolment, '2026-03-01');
    }
    $payment = FeePayments::record(array_map(fn (Enrolment $e): array => [$e->student_id, 28_000], $students));
    $refunds = array_map(fn (FeePaymentLine $line) => FeeRefunds::request($line, 14_000), $payment->lines()->orderBy('id')->get()->all());
    foreach ($students as $enrolment) {
        FeeDues::generate($enrolment, '2026-04-01');
    }
    foreach ($refunds as $refund) {
        FeeConcessions::decideAs($school, $principal, $back, fn () => app(RejectRefund::class)->handle($refund, 'Keep it for April'));
    }

    return $payment;
}

it('advance applied from a screen is the acting user\'s, not the clerk\'s who took the money (C11 carry 1)', function (): void {
    ['school' => $school, 'accountant' => $clerk, 'pema' => $pema] = FeePayments::school();
    $principal = FeeConcessions::userWith($school, Role::Principal);
    $payment = aaHeldBack($school, [$pema], $principal, $clerk);
    $other = ActsInSchool::userWithRole($school, Role::Accountant);
    ActsInSchool::signedIn($school, $other);

    expect(app(ApplyAdvance::class)->handle($pema->student_id, CarbonImmutable::parse('2026-11-15')))->toBe(1)
        ->and(aaApplied())->toBe([['Tuition, April 2026', $payment->receipt_no, 'Nu. 14,000.00', '2026-11-15', $other->id]])
        ->and(aaOwed($pema))->toBe(['Nu. 0.00', 'Nu. 0.00']);
});

it('applies advance for siblings sharing a payment one after another inside a caller\'s transaction', function (): void {
    ['school' => $school, 'accountant' => $clerk, 'pema' => $pema, 'section' => $section] = FeePayments::school();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $principal = FeeConcessions::userWith($school, Role::Principal);
    aaHeldBack($school, [$pema, $karma], $principal, $clerk);

    // In bulk: each student's own call, in id order, the second while the first's locks are still held.
    $ids = [$pema->student_id, $karma->student_id];
    sort($ids);
    $made = Transactions::run(fn (): array => array_map(fn (string $id): int => app(ApplyAdvance::class)->handle($id, CarbonImmutable::parse('2026-11-15')), $ids));

    expect($made)->toBe([1, 1])
        ->and(Outstanding::advancePerStudent())->toBe([])
        ->and(aaOwed($pema))->toBe(['Nu. 0.00', 'Nu. 0.00'])
        ->and(aaOwed($karma))->toBe(['Nu. 0.00', 'Nu. 0.00']);
});
