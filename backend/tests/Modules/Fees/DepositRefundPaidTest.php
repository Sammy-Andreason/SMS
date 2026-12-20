<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\Ledger\FeesAccountUsage;
use App\Modules\Fees\Ledger\FeesSourceReferences;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Posting\DepositRefundPaid;
use App\Modules\Fees\Queries\DepositsHeld;
use App\Modules\Fees\RefundMethod;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\DepositReleases;
use Tests\Support\FeePayments;
use Tests\Support\FeeRefunds;
use Tests\Support\LedgerChart;
use Tests\Support\LockOrder;
use Tests\Support\Money\FeeDocumentChecks;
use Tests\Support\Periods;
use Tests\Support\Postings;

/*
 * The refund part of a release of a security deposit paid back to the family (pilot plan B2.5; spec 4.1, 4.2): marked
 * paid by the accountant once the principal approved the release, under the next number of the one RF- sequence the
 * fee refunds use, posting P20 on the day it was paid: only now does the refund leave Security deposits held.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('marks the Nu. 8,000 refund paid by transfer: voucher RF-2026-000001, Security deposits held debited for the student and the bank credited; the student now holds nothing', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = DepositReleases::school();
    $release = DepositReleases::approved($school, $student, $principal, $accountant);
    expect(DepositsHeld::perStudent()[$student]->format())->toBe('Nu. 8,000.00');

    DepositReleases::markPaid($release);

    expect([$release->status, $release->refund_no, $release->method, $release->paid_from_account_id, $release->reference, $release->paid_on?->toDateString(), $release->paid_at?->toDateTimeString()])
        ->toBe([DepositReleaseStatus::Paid, 'RF-2026-000001', RefundMethod::BankTransfer, FeePayments::account(), 'TR-7701', '2026-11-15', '2026-11-15 10:00:00'])
        ->and(DepositReleases::journal(DepositRefundPaid::SOURCE_TYPE, $release->id, DepositRefundPaid::EVENT))->toBe([
            ['2400', 'Nu. 8,000.00', 'Nu. 0.00', $student],
            ['1100', 'Nu. 0.00', 'Nu. 8,000.00', null],
        ])
        ->and(DepositsHeld::perStudent())->toBe([])
        ->and(app(PartyBalances::class)->balance('fees.deposit', PartyKind::Student, $student)->format())->toBe('Nu. 0.00')
        // Still holding its parts: nothing of the deposit is free.
        ->and(DepositsHeld::available($student)->format())->toBe('Nu. 0.00')
        ->and(AuditEvent::query()->where('action', 'fees.deposit_release.paid')->sole()->subject_id)->toBe($release->id)
        // The bank account it was paid from is in use, and the transfer's number is the matcher's.
        ->and(app(FeesAccountUsage::class)->usesAccount(FeePayments::account()))->toBeTrue()
        ->and(app(FeesSourceReferences::class)->referenceKeys([DepositRefundPaid::SOURCE_TYPE => [$release->id]]))->toBe([DepositRefundPaid::SOURCE_TYPE => [$release->id => 'TR7701']]);
    DepositReleases::assertTied($student);
});

it('numbers fee refunds and deposit refunds in one gapless RF sequence', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = DepositReleases::school();
    // Nu. 1,000 of Pema's held in advance (on no charge), for two fee refunds of Nu. 500.
    $line = FeePayments::record([new PaymentLineInput($student, Money::ngultrum(1_000), [])], ref: 'MB-1002')->lines()->sole();
    $first = FeeRefunds::approve($school, FeeRefunds::request($line, 500), $principal, $accountant);
    FeeRefunds::markPaid($first);
    // No fees part: an approval with one would put the advance held on March first.
    $release = DepositReleases::approved($school, $student, $principal, $accountant, 8_000, 2_500, 0);
    // A refusal takes no number.
    expect(refusedWith(fn () => DepositReleases::markPaid($release, reference: ' ')))->toBe('reference|fees.deposit.release.reference_required');
    DepositReleases::markPaid($release);
    $second = FeeRefunds::approve($school, FeeRefunds::request($line, 500), $principal, $accountant);
    FeeRefunds::markPaid($second, reference: 'TR-5502');

    expect([$first->refresh()->voucher_no, $release->refund_no, $second->refresh()->voucher_no])->toBe(['RF-2026-000001', 'RF-2026-000002', 'RF-2026-000003'])
        ->and(FeeDocumentChecks::numberProblems())->toBe([]);
    DepositReleases::assertTied($student);
});

it('refuses a release not approved, one with no refund part, a day in the future, before its approval or in a closed month, cash from a bank account, and a transfer with no reference', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = DepositReleases::school();
    // Approved on 15 March; March closed since.
    Carbon::setTestNow('2026-03-15 10:00:00');
    $release = DepositReleases::approved($school, $student, $principal, $accountant, 4_000, 0, 0);
    Carbon::setTestNow('2026-11-15 10:00:00');
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole());

    expect(refusedWith(fn () => DepositReleases::markPaid($release, on: '2026-03-20')))->toBe('paid_on|fees.deposit.release.period_closed')
        ->and(refusedWith(fn () => DepositReleases::markPaid($release, on: '2026-11-16')))->toBe('paid_on|fees.deposit.release.paid_on_future')
        ->and(refusedWith(fn () => DepositReleases::markPaid($release, on: '2026-03-14')))->toBe('paid_on|fees.deposit.release.paid_before_approval')
        ->and(refusedWith(fn () => DepositReleases::markPaid($release, RefundMethod::Cash, FeePayments::account('1100'))))->toBe('paid_from_account_id|fees.deposit.release.account_kind')
        ->and(refusedWith(fn () => DepositReleases::markPaid($release, RefundMethod::BankTransfer, FeePayments::account('1010'))))->toBe('paid_from_account_id|fees.deposit.release.account_kind')
        ->and(refusedWith(fn () => DepositReleases::markPaid($release, account: LedgerChart::account('4010')->id)))->toBe('paid_from_account_id|fees.deposit.release.account_invalid')
        ->and(refusedWith(fn () => DepositReleases::markPaid($release, account: (string) Str::uuid7())))->toBe('paid_from_account_id|fees.deposit.release.account_invalid')
        ->and(refusedWith(fn () => DepositReleases::markPaid($release, RefundMethod::Cheque, reference: '  ')))->toBe('reference|fees.deposit.release.reference_required')
        ->and($release->refresh()->status)->toBe(DepositReleaseStatus::Approved)
        ->and(DB::table('document_counters')->where('counter_key', 'refund')->count())->toBe(0);

    // Not approved yet: one waiting is refused, and one with no refund part (it ends at approved) has nothing to pay.
    $none = DepositReleases::approved($school, $student, $principal, $accountant, 0, 0, 2_000);
    $waiting = DepositReleases::ask($student, 1_000, 0, 0);
    expect(refusedWith(fn () => DepositReleases::markPaid($none)))->toBe('release|fees.deposit.release.nothing_to_pay')
        ->and(refusedWith(fn () => DepositReleases::markPaid($waiting)))->toBe('release|fees.deposit.release.not_approved')
        ->and($none->refresh()->status)->toBe(DepositReleaseStatus::Approved);

    // Only fees.deposit.record marks it paid: not the principal.
    ActsInSchool::signedIn($school, $principal);
    expect(fn () => DepositReleases::markPaid($release))->toThrow(AuthorizationException::class);
    ActsInSchool::signedIn($school, $accountant);

    // Cash carries no reference: one typed is dropped.
    // The cash is in the box before it is paid out (the cash guard).
    Postings::cashReceived(8_000, '2026-11-14');
    DepositReleases::markPaid($release, RefundMethod::Cash, reference: 'ignored');
    expect([$release->refresh()->status, $release->method, $release->paid_from_account_id, $release->reference])->toBe([DepositReleaseStatus::Paid, RefundMethod::Cash, FeePayments::account('1010'), null]);
    DepositReleases::assertTied($student);
});

it('does nothing when the same details are sent twice, and refuses other details for a release already paid', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = DepositReleases::school();
    $release = DepositReleases::approved($school, $student, $principal, $accountant);
    DepositReleases::markPaid($release);
    $journals = DB::table('journals')->count();

    // The form sent again (a double click, a stale model): nothing new.
    DepositReleases::markPaid(FeeDepositRelease::query()->findOrFail($release->id));
    expect(DB::table('journals')->count())->toBe($journals)
        ->and(DB::table('document_counters')->where('counter_key', 'refund')->value('next_value'))->toBe(2)
        ->and(refusedWith(fn () => DepositReleases::markPaid($release, reference: 'TR-7702')))->toBe('form|fees.deposit.release.paid_changed')
        ->and(refusedWith(fn () => DepositReleases::markPaid($release, on: '2026-11-14')))->toBe('form|fees.deposit.release.paid_changed')
        ->and(refusedWith(fn () => DepositReleases::markPaid($release, RefundMethod::Cash)))->toBe('form|fees.deposit.release.paid_changed')
        ->and($release->refresh()->refund_no)->toBe('RF-2026-000001');

    // A paid release never changes but by its void.
    expectViolation(fn () => DB::table('fee_deposit_releases')->where('id', $release->id)->update(['reference' => 'TR-9999']), 'fee_deposit_releases_freeze');
    expectViolation(fn () => DB::table('fee_deposit_releases')->where('id', $release->id)->update(['status' => 'approved']), 'fee_deposit_releases_paid_as_marked');
    DepositReleases::assertTied($student);
});

it('takes its locks in the plan\'s order, and no bank journal number lock (R126)', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = DepositReleases::school();
    $release = DepositReleases::approved($school, $student, $principal, $accountant);

    $locks = LockOrder::record(fn () => DepositReleases::markPaid($release));

    // Design 5.5: the student, the fee enrolments, the release, then the month of the day it was paid.
    expect(array_slice($locks, 0, 4))->toBe(['students key share', 'fee_enrolments update', 'fee_deposit_releases update', 'fiscal_periods share'])
        ->and($locks)->not->toContain('bank reference');
});

it('a deposit refund paid in cash may not take cash on hand below nothing (full test walk 2, Major 1)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'student' => $student] = DepositReleases::school();
    $release = DepositReleases::approved($school, $student, $principal, $accountant);
    $refusal = function () use ($release): ?array {
        try {
            DepositReleases::markPaid($release, RefundMethod::Cash, reference: null);
        } catch (FieldError $e) {
            return [$e->field.'|'.$e->messageKey, $e->replace, str_contains((string) __($e->messageKey, $e->replace), 'Nu. ')];
        }

        return null;
    };

    // The refund is Nu. 8,000; the cash box holds Nu. 7,999.
    Postings::post(Postings::request([Postings::line('1010', Side::Debit, 7_999_00), Postings::line('4290', Side::Credit, 7_999_00)], '2026-11-14'));
    expect($refusal())->toBe(['paid_from_account_id|fees.deposit.release.cash_overdrawn', ['available' => 'Nu. 7,999.00'], true])
        ->and($release->refresh()->status)->toBe(DepositReleaseStatus::Approved);

    Postings::post(Postings::request([Postings::line('1010', Side::Debit, 1_00), Postings::line('4290', Side::Credit, 1_00)], '2026-11-15'));
    // The cash balance lock is taken, after the release's row and before the month (review M5).
    $refused = [];
    $locks = LockOrder::record(function () use ($refusal, &$refused): void {
        $refused = $refusal();
    }, balances: true);
    expect($refused)->toBeNull()
        ->and(array_slice($locks, 0, 5))->toBe(['students key share', 'fee_enrolments update', 'fee_deposit_releases update', 'cash balance', 'fiscal_periods share'])
        ->and($release->refresh()->status)->toBe(DepositReleaseStatus::Paid);
    DepositReleases::assertTied($student);
});
