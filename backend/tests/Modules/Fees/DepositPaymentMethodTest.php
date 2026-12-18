<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ApplyAdvance;
use App\Modules\Fees\Actions\ReprintReceipt;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\Ledger\FeesSourceReferences;
use App\Modules\Fees\Livewire\Payments\Index;
use App\Modules\Fees\Livewire\Payments\Receipt;
use App\Modules\Fees\Livewire\Payments\Record;
use App\Modules\Fees\Livewire\StudentFees;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Queries\FeeCollections;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\Queries\StatementRow;
use App\Modules\Fees\Queries\StudentStatement;
use App\Modules\Fees\Reports\FeeReports;
use App\Modules\Fees\Support\DepositNumbers;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\Role;
use App\Platform\Database\Transactions;
use App\Platform\Money\Money;
use App\Platform\Numbering\Numbering;
use App\Platform\Reporting\ReportRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeePayments;
use Tests\Support\Money\FeeDocumentChecks;
use Tests\Support\Postings;

/*
 * A fee payment may come from the security deposit (pilot plan B2.4a; N5, R19, R20): a payment of method `deposit`,
 * into no money account, with no reference, numbered from the deposit counter. It is not money received (left out
 * where an opening credit is), but its line holds advance as any payment's does (read where an opening credit is).
 * Only the release's approval writes one (B2.4b): here the factory makes it, and a stand-in for its P22 journal
 * (anything against the student's advance) keeps the advance tie whole.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * A payment from the security deposit of $ngultrum for $studentId, entered on $on, numbered from the deposit counter,
 * recorded by the signed-in user; with a stand-in for P22 (Sundry income against the student's advance: B2.4b posts
 * the real one, from Security deposits held).
 */
function dpmFromDeposit(string $studentId, int $ngultrum = 5_000, string $on = '2026-03-20'): FeePayment
{
    return Transactions::run(function () use ($studentId, $ngultrum, $on): FeePayment {
        $payment = FeePayment::factory()->fromDeposit()->createOne([
            'receipt_no' => app(Numbering::class)->formatted(DepositNumbers::COUNTER, DepositNumbers::FORMAT, '2026')->number,
            'received_on' => $on, 'entry_date' => $on, 'amount' => Money::ngultrum($ngultrum),
            'recorded_by_user_id' => (string) auth()->id(),
        ]);
        FeePaymentLine::factory()->createOne(['fee_payment_id' => $payment->id, 'student_id' => $studentId, 'amount' => Money::ngultrum($ngultrum)]);
        app(Poster::class)->post(new PostingRequest(CarbonImmutable::parse($on), 'From the security deposit', PaymentRecorded::SOURCE_TYPE, $payment->id, PaymentRecorded::EVENT, [
            Postings::line('4290', Side::Debit, $ngultrum * 100),
            Postings::line(PaymentRecorded::ADVANCE, Side::Credit, $ngultrum * 100, $studentId),
        ]));

        return $payment;
    });
}

/**
 * A report's rows for $params, as the export reads them.
 *
 * @param  array<string, mixed>  $params
 * @return list<array<string, mixed>>
 */
function dpmReport(string $key, array $params = []): array
{
    return array_values([...app(ReportRegistry::class)->get($key)->rows($params)]);
}

it('lets fee_payments hold method deposit with no money account and no reference, and still refuses one with a money account', function (): void {
    ['pema' => $pema] = FeePayments::school();

    $payment = dpmFromDeposit($pema->student_id);

    expect([$payment->method, $payment->deposit_account_id, $payment->bank_ref, $payment->bank_ref_key, $payment->receipt_no])
        ->toBe([PaymentMethod::Deposit, null, null, null, 'DEP-2026-000001'])
        ->and([PaymentMethod::Deposit->value, PaymentMethod::Deposit->needsReference(), PaymentMethod::Deposit->depositKind(), PaymentMethod::Deposit->isReceived()])
        ->toBe(['deposit', false, null, false])
        ->and(__('fees.payment.method.deposit'))->toBe('From the security deposit')
        // A security deposit itself never carries the method: its CHECK names its methods one by one.
        ->and(PaymentMethod::forDeposits())->not->toContain(PaymentMethod::Deposit);

    // Into a money account, or with a reference, it is refused.
    expectViolation(fn () => FeePayment::factory()->createOne(['method' => PaymentMethod::Deposit]), 'fee_payments_deposit_account_unless_opening');
    expectViolation(fn () => FeePayment::factory()->fromDeposit()->createOne(['bank_ref' => 'BT-1', 'bank_ref_key' => 'BT1']), 'fee_payments_reference_by_method');
    // And a cash payment with no account still is.
    expectViolation(fn () => FeePayment::factory()->createOne(['deposit_account_id' => null]), 'fee_payments_deposit_account_unless_opening');
});

it('offers "From the security deposit" on no payment form, and refuses RecordPayment given it', function (): void {
    ['pema' => $pema] = FeePayments::school();
    // The clerk's last payment is one from the deposit: the form still starts on a method it offers.
    dpmFromDeposit($pema->student_id);

    $form = Livewire::test(Record::class)->assertOk();
    expect($form->viewData('methodOptions'))->not->toHaveKey('deposit')
        ->and($form->get('method'))->toBe(PaymentMethod::Mbob->value)
        ->and(PaymentMethod::options(receivedOnly: true))->not->toHaveKey('deposit')
        ->and(refusedWith(fn () => FeePayments::record([[$pema->student_id, 1_000]], method: PaymentMethod::Deposit, ref: null)))->toBe('method|fees.payment.method_invalid');
});

it('keeps a payment of method deposit out of the receipt register, the daily collection, collections by period and the bank line links', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    FeePayments::record([[$pema->student_id, 14_000]], on: '2026-03-20');
    $payment = dpmFromDeposit($pema->student_id, on: '2026-03-20');

    expect(FeeCollections::received()->where('method', PaymentMethod::Deposit)->count())->toBe(0)
        ->and(FeeCollections::received()->count())->toBe(1);
    // (The bank line links read FeeCollections::received() too; the old check on depositAccountIds() could not fail, as
    // a payment from the deposit has no money account: final review A, m15.)

    // The register: one receipt numbered, one listed, none missing or unread (a DEP number there would be unread).
    $register = dpmReport(FeeReports::RECEIPT_REGISTER, ['year' => '2026']);
    $names = array_column($register, 'name');
    expect(in_array('RCT-2026-000001', $names, true))->toBeTrue()
        ->and(in_array('DEP-2026-000001', $names, true))->toBeFalse();
    foreach ($register as $row) {
        if (in_array($row['name'] ?? null, [__('fees.reports.register.missing'), __('fees.reports.register.unread')], true)) {
            expect($row['sequence'])->toBe(0);
        }
    }

    $collections = array_column(dpmReport(FeeReports::COLLECTIONS, ['from' => '2026-03-01', 'to' => '2026-03-31', 'by' => 'method']), 'name');
    $daySheet = array_column(dpmReport(FeeReports::DAILY_COLLECTION, ['day' => '2026-03-20']), 'name');
    expect(in_array(__('fees.payment.method.mbob'), $collections, true))->toBeTrue()
        ->and(in_array(__('fees.payment.method.deposit'), $collections, true))->toBeFalse()
        ->and(in_array('DEP-2026-000001', $daySheet, true))->toBeFalse()
        ->and(in_array(__('fees.payment.method.deposit'), $daySheet, true))->toBeFalse()
        // Banking's matcher reads no reference of it (it has none), and the receipt counter handed out one number.
        ->and(app(FeesSourceReferences::class)->referenceKeys([PaymentRecorded::SOURCE_TYPE => [$payment->id]]))->toBe([])
        ->and(app(Numbering::class)->issued('receipt', '2026'))->toBe(1)
        // Its number is the deposit counter's, checked with the deposit receipts.
        ->and(FeeDocumentChecks::numberProblems())->toBe([]);

    // Its own page: no receipt to print or reprint.
    expect(refusedWith(fn () => app(ReprintReceipt::class)->handle($payment)))->toBe('form|fees.payment.from_deposit.no_receipt');
    http()->get(route('fees.payments.print', ['school' => $school, 'payment' => $payment->id]))->assertNotFound();
});

it('counts its line\'s unallocated money as the student\'s advance: Outstanding, ApplyAdvance, the statement and the advance tie read it as they read an opening credit', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $payment = dpmFromDeposit($pema->student_id, 5_000);

    expect(Outstanding::advancePerStudent()[$pema->student_id]->format())->toBe('Nu. 5,000.00')
        ->and(app(PartyBalances::class)->balance(PaymentRecorded::ADVANCE, PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 5,000.00');

    // Applied to March's tuition (Nu. 14,000) as held advance is: Nu. 9,000 still owed, nothing held.
    app(ApplyAdvance::class)->handle($pema->student_id, CarbonImmutable::parse('2026-11-15'));
    $march = FeeCharge::query()->where('student_id', $pema->student_id)->sole();
    expect(FeeAllocation::query()->where('fee_charge_id', $march->id)->sole()->amount->format())->toBe('Nu. 5,000.00')
        ->and(Outstanding::perStudent()[$pema->student_id]->format())->toBe('Nu. 9,000.00')
        ->and(Outstanding::advancePerStudent())->toBe([]);

    // The statement: the charge, then the money from the deposit as a credit row, tied to the books.
    $statement = StudentStatement::for(Student::query()->findOrFail($pema->student_id), null, null);
    expect(array_map(fn (StatementRow $row): array => [$row->on->toDateString(), $row->kind, $row->credit->format(), $row->balance->format()], $statement->rows))
        ->toBe([['2026-03-01', 'charge', 'Nu. 0.00', 'Nu. 14,000.00'], ['2026-03-20', 'payment', 'Nu. 5,000.00', 'Nu. 9,000.00']])
        ->and($statement->difference->isZero())->toBeTrue()
        ->and($payment->lines()->sole()->student_id)->toBe($pema->student_id);
});

it('refuses VoidPayment on it, and shows no Void button', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    $payment = dpmFromDeposit($pema->student_id);

    // The accountant on the day it was recorded, and the principal, alike (R20).
    expect(app(VoidPayment::class)->allows($payment))->toBeFalse()
        ->and(refusedWith(fn () => app(VoidPayment::class)->handle($payment, 'Typed by mistake')))->toBe('payment|fees.payment.void.from_deposit')
        ->and(__('fees.payment.void.from_deposit'))->toBe('This payment came from the security deposit. Void the deposit release instead.');
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    expect(app(VoidPayment::class)->allows($payment))->toBeFalse()
        ->and(refusedWith(fn () => app(VoidPayment::class)->handle($payment, 'Typed by mistake')))->toBe('payment|fees.payment.void.from_deposit')
        ->and(FeePayment::query()->findOrFail($payment->id)->voided_at)->toBeNull();

    Livewire::test(Receipt::class, ['payment' => $payment])->assertOk()
        ->assertDontSee(__('fees.payments.receipt.void'))
        ->assertDontSee(__('fees.payments.receipt.reprint'))
        ->assertDontSee(__('fees.payments.receipt.open_tab'))
        ->assertSee(__('fees.payment.from_deposit.page_title', ['number' => 'DEP-2026-000001']))
        ->assertSee(__('fees.payment.from_deposit.not_a_receipt'))
        ->assertDontSee(__('fees.opening.credit_not_a_receipt'));
});

it('labels it "From the security deposit" on the statement and the payments list', function (): void {
    ['pema' => $pema] = FeePayments::school();
    dpmFromDeposit($pema->student_id);

    $statement = StudentStatement::for(Student::query()->findOrFail($pema->student_id), null, null);
    $row = collect($statement->rows)->firstWhere('kind', 'payment');
    expect($row?->description)->toBe('From the security deposit, DEP-2026-000001')
        ->and(__('fees.statement.row.payment_from_deposit', ['receipt' => 'DEP-2026-000001']))->toBe('From the security deposit, DEP-2026-000001');

    Livewire::test(Index::class)->assertOk()->assertSee('DEP-2026-000001')->assertSee('From the security deposit');
    Livewire::test(StudentFees::class, ['student' => Student::query()->findOrFail($pema->student_id)])->assertOk()
        ->assertSee('DEP-2026-000001')->assertSee('From the security deposit');
});
