<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ApplyAdvance;
use App\Modules\Fees\Actions\ApproveRefund;
use App\Modules\Fees\Actions\RejectRefund;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\Actions\VoidRefund;
use App\Modules\Fees\Ledger\FeesAccountUsage;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\RefundMethod;
use App\Modules\Fees\RefundStatus;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\JournalLine;
use App\Platform\Approvals\ApprovalRefused;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeCancellations;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\FeeRefunds;
use Tests\Support\LedgerChart;
use Tests\Support\LockOrder;
use Tests\Support\Periods;
use Tests\Support\Postings;

/*
 * Refunds of advance (design 3.6, 4.4 P10, 6.3; D25, D28, D34): only money held in advance is paid back, always
 * approved by the principal, never by its maker, and posted only when it is marked paid. A refund in progress holds
 * its part of the line, so nothing else uses it; a paid refund never changes, and is undone only by its void, which
 * reverses its journal.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

function rfAdvance(string $studentId): string
{
    return app(PartyBalances::class)->balance('fees.advance', PartyKind::Student, $studentId)->format();
}

it('a refund cannot exceed the advance', function (): void {
    ['school' => $school, 'pema' => $pema, 'line' => $line, 'payment' => $payment, 'section' => $section] = FeeRefunds::school();

    expect(refusedWith(fn () => FeeRefunds::request($line, 6_001)))->toBe('amount|fees.refund.more_than_advance')
        ->and(refusedWith(fn () => FeeRefunds::request($line, 0)))->toBe('amount|fees.refund.amount_positive')
        ->and(refusedWith(fn () => FeeRefunds::request($line, reason: ' ')))->toBe('reason|fees.refund.reason_required');

    // A refund in progress holds its part of the line: what is left is Nu. 2,000, for a second refund or for charges.
    $first = FeeRefunds::request($line, 4_000);
    expect([$first->status, $first->amount->format(), $first->student_id, $first->fee_payment_line_id, $first->method, $first->voucher_no])
        ->toBe([RefundStatus::Submitted, 'Nu. 4,000.00', $pema->student_id, $line->id, null, null])
        ->and(refusedWith(fn () => FeeRefunds::request($line, 2_001)))->toBe('amount|fees.refund.more_than_advance')
        ->and(Outstanding::advancePerStudent()[$pema->student_id]->format())->toBe('Nu. 2,000.00')
        // The books move only when it is paid: the advance account still holds all Nu. 6,000.
        ->and(rfAdvance($pema->student_id))->toBe('Nu. 6,000.00');

    // Advance applied to April (by generation, step 5) uses only what no refund holds (carry 1): Nu. 2,000, not
    // Nu. 6,000; and nothing is left for ApplyAdvance after it.
    FeeDues::generate($pema, '2026-04-01');
    expect(FeeAllocation::query()->where('at_receipt', false)->sole()->amount->format())->toBe('Nu. 2,000.00')
        ->and(app(ApplyAdvance::class)->handle($pema->student_id, CarbonImmutable::parse('2026-11-15')))->toBe(0)
        ->and(Outstanding::advancePerStudent())->toBe([])
        ->and(refusedWith(fn () => FeeRefunds::request($line, 1)))->toBe('amount|fees.refund.more_than_advance');

    // The database holds it too, as sms_app: a line is never used beyond its amount, refunds and allocations together.
    expectViolation(fn () => FeeRefund::factory()->create(['student_id' => $pema->student_id, 'fee_payment_line_id' => $line->id, 'amount' => Money::chhetrum(1)]), 'fee_refunds_within_line');
    $april = FeeAllocation::query()->where('at_receipt', false)->sole()->fee_charge_id;
    expectViolation(fn () => FeeAllocation::factory()->create(['fee_payment_line_id' => $line->id, 'fee_charge_id' => $april, 'amount' => Money::chhetrum(1), 'at_receipt' => false]), 'fee_allocations_within_line');
    // And a refund is the line's own student's.
    expectViolation(fn () => FeeRefund::factory()->create(['student_id' => FeeEnrolments::enrol($section, 'Karma')->student_id, 'fee_payment_line_id' => $line->id, 'amount' => Money::chhetrum(1)]), 'fee_refunds_line_student_foreign');

    // Only fees.refund.request asks: the principal, a facilitator and support cannot.
    foreach ([Role::Principal, Role::Facilitator] as $role) {
        ActsInSchool::none();
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
        expect(fn () => FeeRefunds::request($line, 1))->toThrow(AuthorizationException::class);
    }
    ActsInSchool::none();
    ActsInSchool::asSupport($school);
    expect(fn () => FeeRefunds::request($line, 1))->toThrow(AuthorizationException::class)
        ->and(FeeRefund::query()->count())->toBe(1)
        ->and($payment->refresh()->voided_at)->toBeNull();
});

it('a refund of a voided payment\'s line is refused', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'line' => $line, 'payment' => $payment] = FeeRefunds::school();
    FeeConcessions::decideAs($school, $principal, $accountant, fn () => app(VoidPayment::class)->handle($payment, 'Entered twice'));

    expect(refusedWith(fn () => FeeRefunds::request($line, 1_000)))->toBe('line|fees.refund.payment_voided')
        ->and(FeeRefund::query()->count())->toBe(0);
});

it('a refund posts when marked paid, not when approved', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema, 'line' => $line] = FeeRefunds::school();
    $refund = FeeRefunds::request($line);
    $journals = DB::table('journals')->count();

    // Not yet approved: it cannot be paid.
    expect(refusedWith(fn () => FeeRefunds::markPaid($refund)))->toBe('refund|fees.refund.not_approved');

    // Approved by the principal: still nothing posts.
    FeeRefunds::approve($school, $refund, $principal, $accountant);
    expect($refund->refresh()->status)->toBe(RefundStatus::Approved)
        ->and([$refund->decided_by_user_id, $refund->decision?->value])->toBe([$principal->id, 'approved'])
        ->and(DB::table('journals')->count())->toBe($journals)
        ->and(rfAdvance($pema->student_id))->toBe('Nu. 6,000.00');

    // Marked paid by the accountant: its voucher (RF-, D28) and P10 on the day paid.
    FeeRefunds::markPaid($refund);
    $refund->refresh();
    $journal = app(SourceJournals::class)->journal('fees.refund', $refund->id, 'paid');
    expect([$refund->status, $refund->method, $refund->paid_from_account_id, $refund->reference, $refund->voucher_no, $refund->paid_on?->toDateString()])
        ->toBe([RefundStatus::Paid, RefundMethod::BankTransfer, FeePayments::account('1100'), 'TR-5501', 'RF-2026-000001', '2026-11-15'])
        ->and($journal?->entryDate->toDateString())->toBe('2026-11-15')
        ->and(JournalLine::query()->where('journal_id', $journal?->id)->orderBy('line_no')->get()->map(fn (JournalLine $line): array => [$line->account_id, $line->debit_amount->chhetrum, $line->credit_amount->chhetrum, $line->party_id])->all())
        ->toBe([[LedgerChart::account('2100')->id, 600_000, 0, $pema->student_id], [FeePayments::account('1100'), 0, 600_000, null]])
        ->and(rfAdvance($pema->student_id))->toBe('Nu. 0.00')
        ->and(Outstanding::advancePerStudent())->toBe([])
        ->and(AuditEvent::query()->where('action', 'fees.refund.approved')->count())->toBe(1)
        ->and(AuditEvent::query()->where('action', 'fees.refund.paid')->sole()->after)->toMatchArray(['voucher_no' => 'RF-2026-000001', 'status' => 'paid']);

    // A resent save of the same form does nothing twice; other details for it are refused.
    FeeRefunds::markPaid($refund);
    expect(DB::table('journals')->count())->toBe($journals + 1)
        ->and(refusedWith(fn () => FeeRefunds::markPaid($refund, reference: 'TR-9999')))->toBe('form|fees.refund.paid_changed');

    // Only fees.refund.request marks one paid: the principal cannot.
    ActsInSchool::signedIn($school, $principal);
    expect(fn () => FeeRefunds::markPaid($refund))->toThrow(AuthorizationException::class);
});

it('refuses to mark a refund paid on a closed, future or early day, from an account the method does not take, or without a reference', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'line' => $line] = FeeRefunds::school();
    // Asked and approved on 15 March (the payment came on the 12th); March closed since.
    Carbon::setTestNow('2026-03-15 10:00:00');
    $refund = FeeRefunds::approve($school, FeeRefunds::request($line), $principal, $accountant);
    Carbon::setTestNow('2026-11-15 10:00:00');
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole());

    expect(refusedWith(fn () => FeeRefunds::markPaid($refund, on: '2026-03-20')))->toBe('paid_on|fees.refund.period_closed')
        ->and(refusedWith(fn () => FeeRefunds::markPaid($refund, on: '2026-11-16')))->toBe('paid_on|fees.refund.paid_on_future')
        // Before the payment it refunds was in the books, or before the principal approved it (review M2: the
        // advance it pays back may have arisen only later, as a cancellation's release does).
        ->and(refusedWith(fn () => FeeRefunds::markPaid($refund, on: '2026-03-11')))->toBe('paid_on|fees.refund.paid_before_payment')
        ->and(refusedWith(fn () => FeeRefunds::markPaid($refund, on: '2026-03-14')))->toBe('paid_on|fees.refund.paid_before_approval')
        // Cash from cash on hand, a transfer or a cheque from a bank account; never another account.
        ->and(refusedWith(fn () => FeeRefunds::markPaid($refund, RefundMethod::Cash, FeePayments::account('1100'))))->toBe('paid_from_account_id|fees.refund.account_kind')
        ->and(refusedWith(fn () => FeeRefunds::markPaid($refund, RefundMethod::Cheque, FeePayments::account('1010'))))->toBe('paid_from_account_id|fees.refund.account_kind')
        ->and(refusedWith(fn () => FeeRefunds::markPaid($refund, account: LedgerChart::account('4010')->id)))->toBe('paid_from_account_id|fees.refund.account_invalid')
        ->and(refusedWith(fn () => FeeRefunds::markPaid($refund, account: (string) Str::uuid7())))->toBe('paid_from_account_id|fees.refund.account_invalid')
        ->and(refusedWith(fn () => FeeRefunds::markPaid($refund, RefundMethod::Cheque, reference: ' ')))->toBe('reference|fees.refund.reference_required')
        ->and($refund->refresh()->status)->toBe(RefundStatus::Approved)
        ->and(DB::table('document_counters')->where('counter_key', 'refund')->count())->toBe(0);

    // Cash carries no reference: one typed is dropped.
    // The cash is in the box before it is paid out (the cash guard).
    Postings::cashReceived(6_000, '2026-11-14');
    FeeRefunds::markPaid($refund, RefundMethod::Cash, reference: 'ignored');
    expect([$refund->refresh()->method, $refund->paid_from_account_id, $refund->reference])->toBe([RefundMethod::Cash, FeePayments::account('1010'), null]);
});

it('the maker cannot approve a refund', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'line' => $line] = FeeRefunds::school();

    // The accountant holds no fees.refund.approve.
    $refund = FeeRefunds::request($line, 4_000);
    expect(refusedWith(fn () => app(ApproveRefund::class)->handle($refund)))->toBe('decision|'.ApprovalRefused::PERMISSION);

    // Someone who is both accountant and principal asks, and may decide it neither way (D34).
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);
    ActsInSchool::signedIn($school, $both);
    $own = FeeRefunds::request($line, 1_000);
    expect(refusedWith(fn () => app(ApproveRefund::class)->handle($own)))->toBe('decision|'.ApprovalRefused::MAKER)
        ->and(refusedWith(fn () => app(RejectRefund::class)->handle($own, 'No')))->toBe('decision|'.ApprovalRefused::MAKER)
        ->and($own->refresh()->status)->toBe(RefundStatus::Submitted)
        // But they may approve the accountant's.
        ->and(app(ApproveRefund::class)->handle($refund)->status)->toBe(RefundStatus::Approved);
});

it('a rejection needs a reason and frees the advance; a refund is decided once', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema, 'line' => $line] = FeeRefunds::school();
    $refund = FeeRefunds::request($line);

    ActsInSchool::signedIn($school, $principal);
    expect(refusedWith(fn () => app(RejectRefund::class)->handle($refund, ' ')))->toBe('reason|fees.refund.decision_reason_required');
    app(RejectRefund::class)->handle($refund, 'Apply it to next term instead');
    expect([$refund->refresh()->status, $refund->decision_reason])->toBe([RefundStatus::Rejected, 'Apply it to next term instead'])
        ->and(AuditEvent::query()->where('action', 'fees.refund.rejected')->sole()->reason)->toBe('Apply it to next term instead')
        ->and(refusedWith(fn () => app(ApproveRefund::class)->handle($refund)))->toBe('decision|fees.refund.not_submitted')
        ->and(refusedWith(fn () => app(RejectRefund::class)->handle($refund, 'Again')))->toBe('decision|fees.refund.not_submitted')
        ->and(Outstanding::advancePerStudent()[$pema->student_id]->format())->toBe('Nu. 6,000.00');

    // A rejected refund is done with: it is not voided, and the advance may be asked for again.
    ActsInSchool::signedIn($school, $accountant);
    expect(refusedWith(fn () => app(VoidRefund::class)->handle($refund, 'Withdrawn')))->toBe('refund|fees.refund.void.rejected')
        ->and(FeeRefunds::request($line)->status)->toBe(RefundStatus::Submitted);
});

it('voiding an unpaid refund frees the advance and posts nothing', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema, 'line' => $line] = FeeRefunds::school();
    $submitted = FeeRefunds::request($line, 2_000);
    $approved = FeeRefunds::approve($school, FeeRefunds::request($line, 3_000), $principal, $accountant);
    $journals = DB::table('journals')->count();

    expect(refusedWith(fn () => app(VoidRefund::class)->handle($submitted, ' ')))->toBe('reason|fees.refund.void.reason_required');
    app(VoidRefund::class)->handle($submitted, 'The family will take it as credit');
    app(VoidRefund::class)->handle($approved, 'Asked for by mistake');

    expect([$submitted->refresh()->status, $submitted->voided_by_user_id, $submitted->void_reason, $submitted->decision])->toBe([RefundStatus::Void, $accountant->id, 'The family will take it as credit', null])
        ->and([$approved->refresh()->status, $approved->decision?->value])->toBe([RefundStatus::Void, 'approved'])
        ->and(refusedWith(fn () => app(VoidRefund::class)->handle($approved, 'Again')))->toBe('refund|fees.refund.void.already_voided')
        ->and(refusedWith(fn () => FeeRefunds::markPaid($approved)))->toBe('refund|fees.refund.not_approved')
        ->and(DB::table('journals')->count())->toBe($journals)
        ->and(AuditEvent::query()->where('action', 'fees.refund.voided')->count())->toBe(2)
        ->and(Outstanding::advancePerStudent()[$pema->student_id]->format())->toBe('Nu. 6,000.00');
});

it('voiding a paid refund reverses its journal and returns the advance', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema, 'line' => $line] = FeeRefunds::school();
    $refund = FeeRefunds::paid($school, $line, $principal, $accountant);
    expect(rfAdvance($pema->student_id))->toBe('Nu. 0.00');

    app(VoidRefund::class)->handle($refund, 'The transfer bounced back');

    // The reversal lands on the day it was paid (its month is open), under `voided`; the voucher number stays.
    $paid = app(SourceJournals::class)->journal('fees.refund', $refund->id, 'paid');
    $reversal = app(SourceJournals::class)->journal('fees.refund', $refund->id, 'voided');
    expect([$refund->refresh()->status, $refund->voucher_no, $refund->void_reason])->toBe([RefundStatus::Void, 'RF-2026-000001', 'The transfer bounced back'])
        ->and($paid)->not->toBeNull()
        ->and($reversal?->entryDate->toDateString())->toBe('2026-11-15')
        ->and(rfAdvance($pema->student_id))->toBe('Nu. 6,000.00')
        ->and(Outstanding::advancePerStudent()[$pema->student_id]->format())->toBe('Nu. 6,000.00')
        ->and(AuditEvent::query()->where('action', 'fees.refund.voided')->sole()->reason)->toBe('The transfer bounced back')
        ->and(refusedWith(fn () => app(VoidRefund::class)->handle($refund, 'Again')))->toBe('refund|fees.refund.void.already_voided');

    // The advance is the student's to use again, and the next refund takes the next number.
    $next = FeeRefunds::approve($school, FeeRefunds::request($line), $principal, $accountant);
    FeeRefunds::markPaid($next);
    expect($next->refresh()->voucher_no)->toBe('RF-2026-000002');

    // Only fees.refund.request voids one: support cannot.
    ActsInSchool::none();
    ActsInSchool::asSupport($school);
    expect(fn () => app(VoidRefund::class)->handle($next, 'No'))->toThrow(AuthorizationException::class);
});

it('a paid refund cannot be changed', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'line' => $line] = FeeRefunds::school();
    $refund = FeeRefunds::paid($school, $line, $principal, $accountant);
    $rows = fn () => DB::table('fee_refunds')->where('id', $refund->id);

    // As sms_app: what was decided by the decision's trigger; anything else, and any move but to void, by the freeze.
    expectViolation(fn () => $rows()->update(['amount' => 100]), 'fee_refunds_decided');
    expectViolation(fn () => $rows()->update(['reference' => 'TR-0000']), 'fee_refunds_freeze');
    expectViolation(fn () => $rows()->update(['paid_on' => '2026-11-13']), 'fee_refunds_freeze');
    expectViolation(fn () => $rows()->update(['status' => 'approved', 'paid_on' => null, 'voucher_no' => null, 'method' => null, 'paid_from_account_id' => null, 'reference' => null]), 'fee_refunds_freeze');
    expect(fn () => DB::transaction(fn () => $rows()->delete()))->toThrow(QueryException::class, 'permission denied');

    // Voided, it stays void.
    app(VoidRefund::class)->handle($refund, 'Paid in error');
    expectViolation(fn () => $rows()->update(['status' => 'paid', 'voided_at' => null, 'voided_by_user_id' => null, 'void_reason' => null]), 'fee_refunds_freeze');
    expectViolation(fn () => $rows()->update(['void_reason' => 'Another reason']), 'fee_refunds_freeze');
});

it('refuses to void a payment while one of its lines has a refund in progress or paid', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'line' => $line, 'payment' => $payment] = FeeRefunds::school();
    $void = fn () => refusedWith(fn () => FeeConcessions::decideAs($school, $principal, $accountant, fn () => app(VoidPayment::class)->handle($payment, 'The transfer was reversed')));

    $refund = FeeRefunds::request($line);
    expect($void())->toBe('payment|fees.payment.void.refund_held');
    FeeRefunds::approve($school, $refund, $principal, $accountant);
    expect($void())->toBe('payment|fees.payment.void.refund_held');
    FeeRefunds::markPaid($refund);
    expect($void())->toBe('payment|fees.payment.void.refund_held');

    // The database holds it too, as sms_app.
    expectViolation(fn () => DB::table('fee_payments')->where('id', $payment->id)->update(['voided_at' => now(), 'voided_by_user_id' => $principal->id, 'void_reason' => 'x']), 'fee_payments_void_without_refunds');

    // Once the refund is voided (its journal reversed), the payment may be.
    app(VoidRefund::class)->handle($refund->refresh(), 'Paid against the wrong payment');
    expect($void())->toBeNull()
        ->and($payment->refresh()->voided_at)->not->toBeNull();
});

it('a resent refund request is the one saved under the form\'s id', function (): void {
    ['line' => $line] = FeeRefunds::school();
    $id = (string) Str::uuid7();
    $first = FeeRefunds::request($line, 2_000, id: $id);

    expect(FeeRefunds::request($line, 2_000, id: $id)->is($first))->toBeTrue()
        ->and($first->id)->toBe($id)
        ->and(FeeRefund::query()->count())->toBe(1)
        ->and(refusedWith(fn () => FeeRefunds::request($line, 3_000, id: $id)))->toBe('form|fees.refund.changed')
        ->and(refusedWith(fn () => FeeRefunds::request($line, id: 'nope')))->toBe('form|fees.refund.id_invalid');
});

it('takes its locks in the plan\'s order', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'line' => $line] = FeeRefunds::school();

    // Design 5.5: the student, every fee enrolment, the refund, the line's payment (step 6: the line-usage trigger
    // locks it), then the month, before any number.
    $request = LockOrder::record(fn () => FeeRefunds::request($line, 1_000));
    $refund = FeeRefund::query()->sole();
    $approve = FeeConcessions::decideAs($school, $principal, $accountant, fn () => LockOrder::record(fn () => app(ApproveRefund::class)->handle($refund)));
    $paid = LockOrder::record(fn () => FeeRefunds::markPaid($refund));
    $void = LockOrder::record(fn () => app(VoidRefund::class)->handle($refund->refresh(), 'Paid in error'));

    expect($request)->toBe(['students key share', 'fee_enrolments update', 'fee_payments update'])
        ->and($approve)->toBe(['students key share', 'fee_enrolments update', 'fee_refunds update', 'fee_payments update'])
        ->and(array_slice($paid, 0, 5))->toBe(['students key share', 'fee_enrolments update', 'fee_refunds update', 'fee_payments update', 'fiscal_periods share'])
        ->and(array_slice($void, 0, 5))->toBe(['students key share', 'fee_enrolments update', 'fee_refunds update', 'fee_payments update', 'fiscal_periods share']);
});

it('the books leave a refund waiting out of the advance until it is paid', function (): void {
    // A refund submitted and one approved stay as they are at the end of this test, so the after-each check
    // (ledger:verify) ties the books' advance (all Nu. 6,000) to the subledger less refunds paid only.
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema, 'line' => $line] = FeeRefunds::school();
    FeeRefunds::request($line, 1_000);
    FeeRefunds::approve($school, FeeRefunds::request($line, 2_000), $principal, $accountant);

    expect(rfAdvance($pema->student_id))->toBe('Nu. 6,000.00')
        ->and(Outstanding::advancePerStudent(RefundStatus::booked())[$pema->student_id]->format())->toBe('Nu. 6,000.00')
        ->and(Outstanding::advancePerStudent()[$pema->student_id]->format())->toBe('Nu. 3,000.00');
});

it('an account a refund was paid from is in use', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'line' => $line] = FeeRefunds::school();
    $cash = FeePayments::account('1010');
    expect(app(FeesAccountUsage::class)->usesAccount($cash))->toBeFalse();

    // Paid in cash from cash on hand (the payment came into the bank): ArchiveAccount must refuse cash on hand now.
    // The cash is in the box before it is paid out (the cash guard).
    Postings::cashReceived(6_000, '2026-11-14');
    FeeRefunds::markPaid(FeeRefunds::approve($school, FeeRefunds::request($line), $principal, $accountant), RefundMethod::Cash, reference: null);
    expect(app(FeesAccountUsage::class)->usesAccount($cash))->toBeTrue();
});

it('voiding a paid refund whose month has closed reverses it on today\'s date', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema, 'line' => $line] = FeeRefunds::school();
    // Asked, approved and paid in October; dues generated through October so the month can close.
    Carbon::setTestNow('2026-10-20 10:00:00');
    $refund = FeeRefunds::approve($school, FeeRefunds::request($line), $principal, $accountant);
    FeeRefunds::markPaid($refund, on: '2026-10-20');
    Carbon::setTestNow('2026-11-15 10:00:00');
    FeeDues::generate($pema, '2026-11-01');
    foreach (FiscalPeriod::query()->where('starts_on', '>=', '2026-03-01')->where('starts_on', '<=', '2026-10-01')->orderBy('starts_on')->get() as $month) {
        Periods::close($month);
    }

    app(VoidRefund::class)->handle($refund->refresh(), 'The transfer bounced back');

    // October is closed: the reversal lands today (design 3.14), and the advance is back on the books.
    expect(app(SourceJournals::class)->journal('fees.refund', $refund->id, 'paid')?->entryDate->toDateString())->toBe('2026-10-20')
        ->and(app(SourceJournals::class)->journal('fees.refund', $refund->id, 'voided')?->entryDate->toDateString())->toBe('2026-11-15')
        ->and($refund->refresh()->status)->toBe(RefundStatus::Void)
        ->and(rfAdvance($pema->student_id))->toBe(Outstanding::advancePerStudent(RefundStatus::booked())[$pema->student_id]->format());
});

it('the database names a refund of a voided payment apart from one beyond the line', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema, 'line' => $line, 'payment' => $payment] = FeeRefunds::school();
    FeeConcessions::decideAs($school, $principal, $accountant, fn () => app(VoidPayment::class)->handle($payment, 'Entered twice'));

    // As sms_app, round the Action (review M5): RequestRefund answers this name with `line|fees.refund.payment_voided`.
    expectViolation(fn () => FeeRefund::factory()->create(['student_id' => $pema->student_id, 'fee_payment_line_id' => $line->id, 'amount' => Money::chhetrum(1)]), 'fee_refunds_of_standing_payment');
});

it('a refund paid in cash may not take cash on hand below nothing, and the refusal says what it holds (full test walk 2, Major 1)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'line' => $line] = FeeRefunds::school();
    $refund = FeeRefunds::approve($school, FeeRefunds::request($line), $principal, $accountant);
    $refusal = function () use ($refund): ?array {
        try {
            FeeRefunds::markPaid($refund, RefundMethod::Cash, reference: null);
        } catch (FieldError $e) {
            return [$e->field.'|'.$e->messageKey, $e->replace, str_contains((string) __($e->messageKey, $e->replace), 'Nu. ')];
        }

        return null;
    };

    // The fees were paid into the bank: the cash box is empty, then Nu. 1 short of the Nu. 6,000.
    expect($refusal())->toBe(['paid_from_account_id|fees.refund.cash_overdrawn', ['available' => 'Nu. 0.00'], true]);
    Postings::post(Postings::request([Postings::line('1010', Side::Debit, 5_999_00), Postings::line('4290', Side::Credit, 5_999_00)], '2026-11-14'));
    expect($refusal())->toBe(['paid_from_account_id|fees.refund.cash_overdrawn', ['available' => 'Nu. 5,999.00'], true])
        ->and($refund->refresh()->status)->toBe(RefundStatus::Approved)
        ->and(DB::table('document_counters')->where('counter_key', 'refund')->count())->toBe(0);

    Postings::post(Postings::request([Postings::line('1010', Side::Debit, 1_00), Postings::line('4290', Side::Credit, 1_00)], '2026-11-15'));
    // The cash balance lock is taken, after the refund's rows and before the month (review M5).
    $refused = [];
    $locks = LockOrder::record(function () use ($refusal, &$refused): void {
        $refused = $refusal();
    }, balances: true);
    $balance = array_search('cash balance', $locks, true);
    expect($refused)->toBeNull()
        ->and($balance)->toBeInt()
        ->and(array_slice($locks, 0, 2))->toBe(['students key share', 'fee_enrolments update'])
        ->and(array_slice($locks, (int) $balance - 1, 3))->toBe(['fee_payments update', 'cash balance', 'fiscal_periods share'])
        ->and($refund->refresh()->status)->toBe(RefundStatus::Paid)
        ->and(FeeCancellations::net(FeePayments::account('1010')))->toBe('Nu. 0.00');
});
