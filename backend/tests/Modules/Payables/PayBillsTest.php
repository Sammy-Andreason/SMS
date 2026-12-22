<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\AddBankAccount;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Payables\Actions\ArchiveSupplier;
use App\Modules\Payables\Actions\ConfirmOpeningBill;
use App\Modules\Payables\Actions\PayBills;
use App\Modules\Payables\Actions\RecordOpeningBill;
use App\Modules\Payables\Actions\RestoreSupplier;
use App\Modules\Payables\Actions\SaveSupplier;
use App\Modules\Payables\Actions\StoreVoucher;
use App\Modules\Payables\Actions\VoidBill;
use App\Modules\Payables\Actions\VoidBillPayment;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Documents\VoucherPdf;
use App\Modules\Payables\Jobs\RenderVoucherJob;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\Models\BillPaymentAllocation;
use App\Modules\Payables\PayMethod;
use App\Modules\Payables\Queries\BillReads;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Reporting\PdfRenderer;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;
use Tests\Support\LedgerChart;
use Tests\Support\Periods;
use Tests\Support\Postings;

/*
 * Paying supplier bills (design 3.9, 4.4 P13; plan E3; D39, D28, D20): one payment of one supplier settles one or
 * more of its approved bills, each at most what it still owes, by bank transfer, cheque or cash, from a money account of
 * the method's kind, with tax deducted typed by the accountant (D39). P13 posts it; the voucher is numbered PV- per
 * financial year without gaps; a void reverses it and the bills are owed again.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * $journal's lines as [code, debit, credit, party id].
 *
 * @return list<array{string, string, string, ?string}>
 */
function payJournalLines(Journal $journal): array
{
    $codes = [];
    foreach (LedgerAccount::query()->get(['id', 'code']) as $account) {
        $codes[$account->id] = $account->code;
    }

    return array_values($journal->lines()->orderBy('line_no')->get()->map(fn (JournalLine $line): array => [
        $codes[$line->account_id] ?? '', $line->debit_amount->format(), $line->credit_amount->format(), $line->party_id,
    ])->all());
}

it('pays several bills of one supplier in one payment', function (): void {
    Bills::books();
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    $ink = Bills::submitted($druk, 3_000, 'INV-2', '2026-11-12');
    expect($paper->status)->toBe(BillStatus::Approved)->and($ink->status)->toBe(BillStatus::Approved);

    // All of the paper, part of the ink, by transfer from the bank.
    $payment = Bills::pay($druk, [$paper->id => 4_500, $ink->id => 1_000], reference: 'ft-12 345', paidOn: '2026-11-14');

    $journal = Journal::query()->where('source_type', 'payables.bill_payment')->where('source_id', $payment->id)->where('source_event', 'recorded')->sole();
    expect($payment->voucher_no)->toBe('PV-2026-000001')
        ->and($payment->amount->format())->toBe('Nu. 5,500.00')
        ->and($payment->withheld_amount->isZero())->toBeTrue()
        ->and($payment->method)->toBe(PayMethod::BankTransfer)
        ->and($payment->reference)->toBe('ft-12 345')
        ->and($payment->reference_key)->toBe('FT12345')
        ->and($payment->paid_on->toDateString())->toBe('2026-11-14')
        ->and($payment->entry_date->toDateString())->toBe('2026-11-14')
        ->and(BillPaymentAllocation::query()->where('bill_payment_id', $payment->id)->orderBy('amount')->get()->map(fn (BillPaymentAllocation $a): array => [$a->bill_id, $a->amount->format()])->all())
        ->toBe([[$ink->id, 'Nu. 1,000.00'], [$paper->id, 'Nu. 4,500.00']])
        // The paper is paid; the ink owes the rest.
        ->and(BillReads::owed([$paper->id, $ink->id]))->toEqual([$ink->id => Money::ngultrum(2_000)])
        ->and(BillReads::owedBySupplier())->toEqual([$druk->id => Money::ngultrum(2_000)])
        ->and(payJournalLines($journal))->toBe([
            ['2000', 'Nu. 5,500.00', 'Nu. 0.00', $druk->id],
            ['1100', 'Nu. 0.00', 'Nu. 5,500.00', null],
        ])
        ->and($journal->entry_date->toDateString())->toBe('2026-11-14')
        // Its voucher was rendered and stored once the payment committed.
        ->and($payment->fresh()?->voucher_file_id)->not->toBeNull()
        ->and(AuditEvent::query()->where('action', 'payables.bill_payment.recorded')->where('subject_id', $payment->id)->count())->toBe(1);
});

it('cannot pay more than is owed', function (): void {
    [$school] = Bills::books();
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');

    expect(refusedWith(fn () => Bills::pay($druk, [$paper->id => 4_501])))->toBe('bills|payables.payment.over_owed');
    Bills::pay($druk, [$paper->id => 4_000]);
    // What is owed is read again: Nu. 500 is left, so Nu. 600 is too much and Nu. 500 pays it off.
    expect(refusedWith(fn () => Bills::pay($druk, [$paper->id => 600])))->toBe('bills|payables.payment.over_owed')
        ->and(refusedWith(fn () => Bills::pay($druk, [$paper->id => 500])))->toBeNull()
        ->and(BillReads::owed([$paper->id]))->toBe([])
        ->and(refusedWith(fn () => Bills::pay($druk, [$paper->id => 1])))->toBe('bills|payables.payment.over_owed');

    // A bill not approved, or another supplier's, is not paid here; nor is a payment of nothing.
    $tashi = Bills::supplier('Tashi Hardware');
    $theirs = Bills::submitted($tashi, 2_000, 'T-1');
    $waiting = Bills::submitted($druk, 40_000, 'INV-9');
    $draft = Bills::draft($druk, number: 'INV-10');
    expect(refusedWith(fn () => Bills::pay($druk, [$theirs->id => 100])))->toBe('bills|payables.payment.bill_not_payable')
        ->and(refusedWith(fn () => Bills::pay($druk, [$waiting->id => 100])))->toBe('bills|payables.payment.bill_not_payable')
        ->and(refusedWith(fn () => Bills::pay($druk, [$draft->id => 100])))->toBe('bills|payables.payment.bill_not_payable')
        ->and(refusedWith(fn () => Bills::pay($druk, [])))->toBe('bills|payables.payment.no_bills')
        ->and(refusedWith(fn () => Bills::pay($tashi, [$theirs->id => 100], withheld: 100)))->toBe('withheld|payables.payment.withheld_too_much')
        ->and(refusedWith(fn () => Bills::pay($tashi, [$theirs->id => 100], method: PayMethod::Cash)))->toBe('paid_from_account_id|payables.payment.account_kind')
        ->and(refusedWith(fn () => Bills::pay($tashi, [$theirs->id => 100], method: PayMethod::Cash, account: '1010', reference: 'X')))->toBe('reference|payables.payment.reference_for_cash')
        ->and(refusedWith(fn () => Bills::pay($tashi, [$theirs->id => 100], reference: null)))->toBe('reference|payables.payment.reference_required')
        ->and(refusedWith(fn () => Bills::pay($tashi, [$theirs->id => 100], paidOn: '2026-11-16')))->toBe('paid_on|payables.payment.date_future')
        // Paid before the bill was entered in the books.
        ->and(refusedWith(fn () => Bills::pay($tashi, [$theirs->id => 100], paidOn: '2026-11-09')))->toBe('paid_on|payables.payment.before_bill')
        ->and(BillPayment::query()->count())->toBe(2);

    // Cash from cash on hand, with no reference, goes through.
    // The cash is in the box before it is paid out (the cash guard).
    Postings::cashReceived(100, '2026-11-14');
    expect(Bills::pay($tashi, [$theirs->id => 100], method: PayMethod::Cash, account: '1010', reference: null)->reference_key)->toBeNull();

    // Only the accountant pays (payables.bill.pay).
    Bills::principal($school);
    expect(fn () => Bills::pay($tashi, [$theirs->id => 100]))->toThrow(AuthorizationException::class);
});

it('tax deducted goes to its payable account', function (): void {
    Bills::books();
    $druk = Bills::supplier();
    $repair = Bills::submitted($druk, 9_000, 'INV-1');
    $paper = Bills::submitted($druk, 3_500, 'INV-2');

    // Nu. 12,500 owed; Nu. 250 deducted at source (D39, typed); Nu. 12,250 leaves the bank.
    $payment = Bills::pay($druk, [$repair->id => 9_000, $paper->id => 3_500], withheld: 250);

    $journal = Journal::query()->where('source_type', 'payables.bill_payment')->where('source_id', $payment->id)->sole();
    expect($payment->amount->format())->toBe('Nu. 12,250.00')
        ->and($payment->withheld_amount->format())->toBe('Nu. 250.00')
        ->and(payJournalLines($journal))->toBe([
            ['2000', 'Nu. 12,500.00', 'Nu. 0.00', $druk->id],
            ['1100', 'Nu. 0.00', 'Nu. 12,250.00', null],
            ['2200', 'Nu. 0.00', 'Nu. 250.00', null],
        ])
        // Both bills are paid in full: the tax deducted counts as paid to the supplier.
        ->and(BillReads::owedBySupplier())->toBe([]);
});

it('voiding a payment reopens the bills', function (): void {
    Bills::books();
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    $ink = Bills::submitted($druk, 3_000, 'INV-2');
    $payment = Bills::pay($druk, [$paper->id => 4_500, $ink->id => 3_000], withheld: 100, paidOn: '2026-11-14');
    expect(BillReads::owedBySupplier())->toBe([]);

    // The accountant, the day it was recorded, voids it with a reason.
    $voided = app(VoidBillPayment::class)->handle($payment, 'Sent to the wrong account');

    $original = Journal::query()->where('source_type', 'payables.bill_payment')->where('source_id', $payment->id)->where('source_event', 'recorded')->sole();
    $reversal = Journal::query()->where('source_type', 'payables.bill_payment')->where('source_id', $payment->id)->where('source_event', 'voided')->sole();
    expect($voided->voided_at)->not->toBeNull()
        ->and($voided->void_reason)->toBe('Sent to the wrong account')
        ->and($voided->voucher_no)->toBe('PV-2026-000001')
        ->and($reversal->reverses_journal_id)->toBe($original->id)
        ->and($reversal->entry_date->toDateString())->toBe('2026-11-14')
        ->and(payJournalLines($reversal))->toBe([
            ['2000', 'Nu. 0.00', 'Nu. 7,500.00', $druk->id],
            ['1100', 'Nu. 7,400.00', 'Nu. 0.00', null],
            ['2200', 'Nu. 100.00', 'Nu. 0.00', null],
        ])
        // The allocations stay, but no longer count: both bills are owed in full again.
        ->and(BillPaymentAllocation::query()->where('bill_payment_id', $payment->id)->count())->toBe(2)
        ->and(BillReads::owedBySupplier())->toEqual([$druk->id => Money::ngultrum(7_500)])
        ->and(AuditEvent::query()->where('action', 'payables.bill_payment.voided')->where('subject_id', $payment->id)->sole()->reason)->toBe('Sent to the wrong account')
        // Once only, and with a reason.
        ->and(refusedWith(fn () => app(VoidBillPayment::class)->handle($payment, 'Again')))->toBe('payment|payables.payment.void.already_voided');

    $again = Bills::pay($druk, [$paper->id => 4_500]);
    expect(refusedWith(fn () => app(VoidBillPayment::class)->handle($again, '  ')))->toBe('reason|payables.payment.void.reason_required');
});

it('a bill with a payment cannot be voided until the payment is', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    $payment = Bills::pay($druk, [$paper->id => 1_000]);

    Bills::principal($school);
    expect(app(VoidBill::class)->allows($paper))->toBeFalse()
        ->and(refusedWith(fn () => app(VoidBill::class)->handle($paper, 'Wrong supplier')))->toBe('bill|payables.bill.void.paid')
        ->and($paper->fresh()?->status)->toBe(BillStatus::Approved);

    ActsInSchool::signedIn($school, $accountant);
    app(VoidBillPayment::class)->handle($payment, 'Paid against the wrong bill');

    Bills::principal($school);
    expect(app(VoidBill::class)->allows($paper))->toBeTrue()
        ->and(app(VoidBill::class)->handle($paper, 'Wrong supplier')->status)->toBe(BillStatus::Void)
        ->and(BillReads::owedBySupplier())->toBe([]);
});

it('a double submit records one payment and one voucher', function (): void {
    Bills::books();
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    $id = (string) Str::uuid7();

    // The whole bill, twice under one form id: the second finds the first (it is not refused as paid already).
    $first = Bills::pay($druk, [$paper->id => 4_500], id: $id);
    $second = Bills::pay($druk, [$paper->id => 4_500], id: $id);

    expect($second->id)->toBe($first->id)
        ->and($second->voucher_no)->toBe('PV-2026-000001')
        ->and(BillPayment::query()->count())->toBe(1)
        ->and(BillPaymentAllocation::query()->count())->toBe(1)
        ->and(Journal::query()->where('source_type', 'payables.bill_payment')->count())->toBe(1)
        ->and(StoredFile::query()->where('original_name', 'like', 'PV-%')->count())->toBe(1)
        ->and(AuditEvent::query()->where('action', 'payables.bill_payment.recorded')->count())->toBe(1)
        // The same id with other details is another payment, refused.
        ->and(refusedWith(fn () => Bills::pay($druk, [$paper->id => 4_000], id: $id)))->toBe('form|payables.payment.changed')
        ->and(refusedWith(fn () => Bills::pay($druk, [$paper->id => 1], id: 'not-a-uuid')))->toBe('form|payables.payment.id_invalid');
});

it('voucher numbers are gapless per financial year', function (): void {
    Bills::books();
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 9_000, 'INV-1');

    $one = Bills::pay($druk, [$paper->id => 1_000]);
    // A refusal takes no number.
    expect(refusedWith(fn () => Bills::pay($druk, [$paper->id => 9_000])))->toBe('bills|payables.payment.over_owed');
    $two = Bills::pay($druk, [$paper->id => 1_000]);

    // The next financial year (made ahead with the books) starts again from 1.
    Carbon::setTestNow('2027-01-05 10:00:00');
    $three = Bills::pay($druk, [$paper->id => 1_000], paidOn: '2027-01-04');

    expect([$one->voucher_no, $two->voucher_no, $three->voucher_no])->toBe(['PV-2026-000001', 'PV-2026-000002', 'PV-2027-000001']);
});

it('a payment dated in a closed month is refused, then posts on today', function (): void {
    Bills::books();
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');

    Carbon::setTestNow('2026-12-10 10:00:00');
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());

    expect(refusedWith(fn () => Bills::pay($druk, [$paper->id => 4_500], paidOn: '2026-11-28')))->toBe('paid_on|payables.payment.period_closed')
        ->and(BillPayment::query()->count())->toBe(0);

    $payment = Bills::pay($druk, [$paper->id => 4_500], paidOn: '2026-11-28', postToday: true);
    expect($payment->paid_on->toDateString())->toBe('2026-11-28')
        ->and($payment->entry_date->toDateString())->toBe('2026-12-10')
        ->and(Journal::query()->where('source_id', $payment->id)->sole()->entry_date->toDateString())->toBe('2026-12-10');
});

it('a void of a payment whose month is closed is reversed on today', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    $payment = Bills::pay($druk, [$paper->id => 4_500], paidOn: '2026-11-14');

    Carbon::setTestNow('2026-12-10 10:00:00');
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());
    Bills::principal($school);
    app(VoidBillPayment::class)->handle($payment, 'Cheque bounced');

    expect(Journal::query()->where('source_id', $payment->id)->where('source_event', 'voided')->sole()->entry_date->toDateString())->toBe('2026-12-10')
        ->and(BillReads::owedBySupplier())->toEqual([$druk->id => Money::ngultrum(4_500)]);
    unset($accountant);
});

it('the accountant cannot void yesterday\'s payment', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    $payment = Bills::pay($druk, [$paper->id => 4_500]);
    expect(app(VoidBillPayment::class)->allows($payment))->toBeTrue();

    // The next school day (D20): the accountant no longer may; the principal may.
    Carbon::setTestNow('2026-11-16 09:00:00');
    expect(app(VoidBillPayment::class)->allows($payment))->toBeFalse()
        ->and(fn () => app(VoidBillPayment::class)->handle($payment, 'Typed wrong'))->toThrow(AuthorizationException::class);

    Bills::principal($school);
    expect(app(VoidBillPayment::class)->allows($payment))->toBeTrue();
    $voided = app(VoidBillPayment::class)->handle($payment, 'Cheque bounced');
    expect($voided->voided_at)->not->toBeNull()
        // The month is open: the reversal is dated the payment's own day.
        ->and(Journal::query()->where('source_id', $payment->id)->where('source_event', 'voided')->sole()->entry_date->toDateString())->toBe('2026-11-15');
    unset($accountant);
});

it('an opening bill is paid like any approved bill', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();
    $opening = app(RecordOpeningBill::class)->handle($druk->id, 'OLD-7', CarbonImmutable::parse('2026-10-20'), CarbonImmutable::parse('2026-11-20'), Money::ngultrum(30_000), 'Owed in the old books');
    // Above the approval limit: confirmed by the principal first (review I1).
    Bills::principal($school);
    app(ConfirmOpeningBill::class)->handle($opening);
    ActsInSchool::signedIn($school, $accountant);

    // Paid in part, on or after the switch-over date its journal is dated.
    $payment = Bills::pay($druk, [$opening->id => 10_000], paidOn: '2026-11-01');

    expect($payment->voucher_no)->toBe('PV-2026-000001')
        ->and(BillReads::owed([$opening->id]))->toEqual([$opening->id => Money::ngultrum(20_000)])
        ->and(BillReads::owedBySupplier())->toEqual([$druk->id => Money::ngultrum(20_000)]);
});

/**
 * PayBills called straight, by transfer with a number, nothing deducted.
 *
 * @param  array<string, Money>  $amounts
 */
function payWith(array $amounts, string $supplierId, string $accountId, string $paidOn = '2026-11-15'): BillPayment
{
    return app(PayBills::class)->handle((string) Str::uuid7(), $supplierId, $amounts, PayMethod::BankTransfer, $accountId, 'FT-1', CarbonImmutable::parse($paidOn), Money::zero());
}

it('refuses a payment with no supplier, no amount, no account, or a day before the books', function (): void {
    Bills::books();
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    $bank = LedgerChart::account('1100')->id;

    expect(refusedWith(fn () => payWith([$paper->id => Money::ngultrum(100)], (string) Str::uuid7(), $bank)))->toBe('supplier|payables.payment.supplier_unknown')
        ->and(refusedWith(fn () => payWith([$paper->id => Money::zero()], $druk->id, $bank)))->toBe('bills|payables.payment.amount_required')
        ->and(refusedWith(fn () => payWith(['not-a-bill' => Money::ngultrum(100)], $druk->id, $bank)))->toBe('bills|payables.payment.bill_not_payable')
        ->and(refusedWith(fn () => payWith([$paper->id => Money::ngultrum(100)], $druk->id, (string) Str::uuid7())))->toBe('paid_from_account_id|payables.payment.account_invalid')
        // Expenses are no money account.
        ->and(refusedWith(fn () => payWith([$paper->id => Money::ngultrum(100)], $druk->id, LedgerChart::account('5120')->id)))->toBe('paid_from_account_id|payables.payment.account_invalid')
        ->and(refusedWith(fn () => payWith([$paper->id => Money::ngultrum(100)], $druk->id, $bank, '2026-10-31')))->toBe('paid_on|payables.payment.before_switch_over')
        ->and(BillPayment::query()->count())->toBe(0);
});

it('a failed voucher render leaves the payment and queues a retry, which stores it once', function (): void {
    [$school] = Bills::books();
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    $ink = Bills::submitted($druk, 3_000, 'INV-2');
    $disk = config('files.disk');
    // The files disk refuses every write (a full or unreachable disk).
    config(['filesystems.disks.broken' => ['driver' => 'local', 'root' => '/dev/null/nowhere', 'throw' => false], 'files.disk' => 'broken']);
    Queue::fake();

    $payment = Bills::pay($druk, [$paper->id => 4_500]);
    $voided = Bills::pay($druk, [$ink->id => 3_000]);

    expect($payment->fresh()?->voucher_file_id)->toBeNull()
        ->and(Journal::query()->where('source_id', $payment->id)->count())->toBe(1);
    Queue::assertPushed(RenderVoucherJob::class, fn (RenderVoucherJob $job): bool => $job->paymentId === $payment->id && $job->schoolId === $school->id);
    app(VoidBillPayment::class)->handle($voided, 'Paid twice');

    // The disk is back: the job stores the voucher, once; a voided payment gets no original.
    config(['files.disk' => $disk]);
    ActsInSchool::none();
    foreach ([$payment, $payment, $voided] as $each) {
        inSchool($school, fn () => (new RenderVoucherJob($each->id))->handle(app(StoreVoucher::class)));
    }

    expect(inSchool($school, fn (): ?string => BillPayment::query()->whereKey($payment->id)->sole()->voucher_file_id))->not->toBeNull()
        ->and(inSchool($school, fn (): ?string => BillPayment::query()->whereKey($voided->id)->sole()->voucher_file_id))->toBeNull()
        ->and(inSchool($school, fn (): int => StoredFile::query()->where('original_name', 'like', 'PV-%')->count()))->toBe(1);
});

it('the voucher names the bills, the tax deducted and the amount in words, and the supplier\'s account by its ending only', function (): void {
    Bills::books();
    $druk = app(SaveSupplier::class)->handle(null, ['name' => 'Druk Stationers', 'tax_no' => 'TPN-555', 'payment_terms_days' => 0, 'bank_name' => 'Bank of Bhutan', 'bank_account_no' => '200123456789']);
    $paper = Bills::submitted($druk, 9_000, 'INV-1');
    $ink = Bills::submitted($druk, 3_500, 'INV-2');
    $payment = Bills::pay($druk, [$paper->id => 9_000, $ink->id => 3_500], withheld: 250, reference: 'FT-777');

    $html = app(PdfRenderer::class)->html(VoucherPdf::VIEW, app(VoucherPdf::class)->contents($payment));
    expect($html)->toContain('PV-2026-000001')->toContain('Druk Stationers')->toContain('TPN-555')
        ->toContain('INV-1')->toContain('INV-2')->toContain('Nu. 9,000.00')->toContain('Nu. 3,500.00')
        ->toContain('Nu. 12,500.00')->toContain('Nu. 250.00')->toContain('Nu. 12,250.00')
        ->toContain('Ngultrum twelve thousand two hundred fifty only')->toContain('FT-777')
        ->toContain('Bank of Bhutan, ending 6789')
        // Lines to sign, as a paper voucher has (live test M6).
        ->toContain(e(__('payables.voucher.prepared_by')))->toContain(e(__('payables.voucher.approved_by')))->toContain(e(__('payables.voucher.received_by')));
    expect(str_contains($html, '200123456789'))->toBeFalse()
        ->and(str_contains($html, __('payables.voucher.void_mark')))->toBeFalse();

    // A voided payment's copy is marked VOID, with when, by whom and why.
    app(VoidBillPayment::class)->handle($payment, 'Sent to the wrong account');
    $void = app(PdfRenderer::class)->html(VoucherPdf::VIEW, app(VoucherPdf::class)->contents($payment->fresh() ?? $payment));
    expect($void)->toContain(__('payables.voucher.void_mark'))->toContain('Sent to the wrong account');
});

it('a payment is not voided while its supplier is archived, so an archived supplier is never owed', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    $payment = Bills::pay($druk, [$paper->id => 4_500]);

    // Paid in full, so the supplier may be archived; then the payment's void is refused, and not offered.
    app(ArchiveSupplier::class)->handle($druk);
    expect(refusedWith(fn () => app(VoidBillPayment::class)->handle($payment, 'Paid twice')))->toBe('payment|payables.payment.void.supplier_archived')
        ->and(app(VoidBillPayment::class)->allows($payment))->toBeFalse()
        ->and($payment->fresh()?->voided_at)->toBeNull()
        ->and(BillReads::owedBySupplier())->toBe([]);

    // Restored, the void goes through and the bill is owed again.
    app(RestoreSupplier::class)->handle($druk->fresh() ?? $druk);
    expect(app(VoidBillPayment::class)->allows($payment))->toBeTrue();
    app(VoidBillPayment::class)->handle($payment, 'Paid twice');
    expect(BillReads::owedBySupplier())->toEqual([$druk->id => Money::ngultrum(4_500)]);
    unset($school, $accountant);
});

it('refuses tax deducted below nothing, an overlong reference, and the form of a voided payment sent again', function (): void {
    Bills::books();
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    $pay = fn (Money $withheld, ?string $reference = 'FT-1', ?string $id = null): BillPayment => app(PayBills::class)->handle(
        $id ?? (string) Str::uuid7(), $druk->id, [$paper->id => Money::ngultrum(100)], PayMethod::BankTransfer, LedgerChart::account('1100')->id, $reference, CarbonImmutable::parse('2026-11-15'), $withheld,
    );

    expect(refusedWith(fn () => $pay(Money::zero()->minusAllowingNegative(Money::chhetrum(1)))))->toBe('withheld|payables.payment.withheld_negative')
        ->and(refusedWith(fn () => $pay(Money::zero(), str_repeat('9', 51))))->toBe('reference|payables.payment.reference_too_long')
        ->and(BillPayment::query()->count())->toBe(0);

    // A form whose payment was voided since is not that payment recorded again (as E2b rules for an opening bill).
    $id = (string) Str::uuid7();
    $payment = $pay(Money::zero(), 'FT-1', $id);
    app(VoidBillPayment::class)->handle($payment, 'Wrong bill');
    expect(refusedWith(fn () => $pay(Money::zero(), 'FT-1', $id)))->toBe('form|payables.payment.id_voided')
        ->and(BillPayment::query()->count())->toBe(1);
});

it('a voucher number taken by a payment rolled back is given again', function (): void {
    Bills::books();
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');

    // The payment is written, numbered and posted, then its caller's transaction rolls back.
    try {
        DB::transaction(function () use ($druk, $paper): void {
            expect(Bills::pay($druk, [$paper->id => 1_000])->voucher_no)->toBe('PV-2026-000001');

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(BillPayment::query()->count())->toBe(0)
        ->and(Bills::pay($druk, [$paper->id => 1_000])->voucher_no)->toBe('PV-2026-000001');
});

it('refuses a transfer or cheque number already on a standing payment from the same bank, naming its voucher (live test M5)', function (): void {
    Bills::books();
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    $ink = Bills::submitted($druk, 900, 'INV-2');
    $first = Bills::pay($druk, [$paper->id => 1_000], reference: 'TRF-LT31434');

    // The same number told apart only by case, spaces or dashes, from the same bank: refused, naming the earlier voucher.
    $refused = null;
    try {
        Bills::pay($druk, [$ink->id => 900], reference: 'trf lt 31434');
    } catch (FieldError $e) {
        $refused = $e;
    }
    expect($refused?->field)->toBe('reference')->and($refused?->messageKey)->toBe('payables.payment.reference_taken')
        ->and($refused?->message())->toContain($first->voucher_no)
        ->and(BillPayment::query()->count())->toBe(1);

    // Another bank account, or once the first is voided, the number is free; a double submit is still the one payment.
    $other = app(AddBankAccount::class)->handle('BNB current');
    expect(Bills::pay($druk, [$paper->id => 500], account: $other->code, reference: 'TRF-LT31434')->exists)->toBeTrue();
    app(VoidBillPayment::class)->handle($first, 'Keyed against the wrong bill');
    $id = (string) Str::uuid7();
    $again = Bills::pay($druk, [$ink->id => 900], reference: 'TRF-LT31434', id: $id);
    expect(Bills::pay($druk, [$ink->id => 900], reference: 'TRF-LT31434', id: $id)->id)->toBe($again->id);
});

it('refuses a number another supplier\'s payment from the same bank already carries, and gives its voucher number again (review minor 1)', function (): void {
    Bills::books();
    $druk = Bills::supplier();
    $tashi = Bills::supplier('Tashi Hardware');
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    $nails = Bills::submitted($tashi, 800, 'TH-7');
    $first = Bills::pay($druk, [$paper->id => 1_000], reference: 'CHQ-552');

    $refused = null;
    try {
        Bills::pay($tashi, [$nails->id => 800], reference: 'chq 552');
    } catch (FieldError $e) {
        $refused = $e;
    }
    expect($refused?->field)->toBe('reference')->and($refused?->messageKey)->toBe('payables.payment.reference_taken')
        ->and($refused?->message())->toContain($first->voucher_no)->toContain('Druk Stationers')
        ->and(BillPayment::query()->count())->toBe(1);

    // The refusal rolled its voucher number back: the next payment takes it, with no gap.
    expect(Bills::pay($tashi, [$nails->id => 800], reference: 'CHQ-553')->voucher_no)->toBe('PV-2026-000002');
});
