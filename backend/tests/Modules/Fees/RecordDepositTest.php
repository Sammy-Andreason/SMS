<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\Input\RecordDepositInput;
use App\Modules\Fees\Actions\Input\RecordPaymentInput;
use App\Modules\Fees\Actions\RecordDeposit;
use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\DuplicateWarningKind;
use App\Modules\Fees\Ledger\FeesSubledgerChecks;
use App\Modules\Fees\Livewire\Payments\Record;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Queries\DepositsHeld;
use App\Modules\Fees\Queries\DuplicateReference;
use App\Modules\Fees\Queries\DuplicateWarning;
use App\Modules\Fees\Queries\FeeCollections;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\Queries\StatementRow;
use App\Modules\Fees\Queries\StudentStatement;
use App\Modules\Ledger\Actions\AddBankAccount;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Verify\LedgerVerifier;
use App\Modules\People\Models\Student;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Numbering\Numbering;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\LedgerChart;
use Tests\Support\Money\ChecksBooksAfterEach;
use Tests\Support\Periods;
use Tests\Support\Postings;

/*
 * A student's security deposit received (pilot plan B2.2a; spec 4.1 to 4.3; Review Focus 2): numbered DEP- from its own
 * counter, posted P24 (the money account against Security deposits held for the student), never fees owed, advance
 * or income; its bank journal number checked against the student's own deposits (always), another student's
 * deposits and the fee receipts (unless "the same transfer"); and tied per student to the books.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** The deposit form's submission: by default Nu. 12,500 by bank transfer into the bank on 12 March 2026, number BT-5001. */
function rdInput(string $studentId, int $ngultrum = 12_500, ?string $id = null, string $on = '2026-03-12', PaymentMethod $method = PaymentMethod::BankTransfer, ?string $account = null, ?string $ref = 'BT-5001', bool $same = false, bool $postOnToday = false): RecordDepositInput
{
    $account ??= $method === PaymentMethod::Cash ? FeePayments::account('1010') : FeePayments::account();

    return new RecordDepositInput($id ?? (string) Str::uuid7(), $studentId, Money::ngultrum($ngultrum), CarbonImmutable::parse($on), $method, $account, $ref, $same, $postOnToday, 'Dechen Dorji');
}

function rdRecord(string $studentId, int $ngultrum = 12_500, ?string $id = null, string $on = '2026-03-12', PaymentMethod $method = PaymentMethod::BankTransfer, ?string $account = null, ?string $ref = 'BT-5001', bool $same = false, bool $postOnToday = false): FeeDeposit
{
    return app(RecordDeposit::class)->handle(rdInput($studentId, $ngultrum, $id, $on, $method, $account, $ref, $same, $postOnToday));
}

/**
 * The deposit's journal as [account code, debit, credit, student], in line order.
 *
 * @return list<array{string, string, string, string|null}>
 */
function rdJournal(FeeDeposit $deposit): array
{
    $journal = app(SourceJournals::class)->journal(DepositReceived::SOURCE_TYPE, $deposit->id, DepositReceived::EVENT);

    return array_values(JournalLine::query()->where('journal_id', $journal?->id)->with('account:id,code')->orderBy('line_no')->get()
        ->map(fn (JournalLine $line): array => [$line->account->code ?? '', $line->debit_amount->format(), $line->credit_amount->format(), $line->party_id])->all());
}

/** @return list<string> ledger:verify's findings in the current school */
function rdVerify(): array
{
    return app(LedgerVerifier::class)->run()->lines();
}

it('records a deposit of Nu. 12,500 by bank transfer: receipt DEP-2026-000001, the bank debited and Security deposits held credited for the student', function (): void {
    ['pema' => $pema, 'accountant' => $accountant] = FeePayments::school();

    $deposit = rdRecord($pema->student_id);

    expect($deposit->receipt_no)->toBe('DEP-2026-000001')
        ->and([$deposit->student_id, $deposit->amount->format(), $deposit->received_on->toDateString(), $deposit->entry_date->toDateString(), $deposit->method, $deposit->bank_ref, $deposit->bank_ref_key])
        ->toEqual([$pema->student_id, 'Nu. 12,500.00', '2026-03-12', '2026-03-12', PaymentMethod::BankTransfer, 'BT-5001', 'BT5001'])
        ->and([$deposit->deposit_account_id, $deposit->same_transfer, $deposit->payer_name, $deposit->recorded_by_user_id])->toBe([FeePayments::account(), false, 'Dechen Dorji', $accountant->id])
        ->and(rdJournal($deposit))->toBe([
            ['1100', 'Nu. 12,500.00', 'Nu. 0.00', null],
            ['2400', 'Nu. 0.00', 'Nu. 12,500.00', $pema->student_id],
        ])
        ->and(app(PartyBalances::class)->balance('fees.deposit', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 12,500.00')
        ->and(DepositsHeld::perStudent())->toEqual([$pema->student_id => Money::ngultrum(12_500)])
        ->and(DepositsHeld::available($pema->student_id)->format())->toBe('Nu. 12,500.00');

    $event = AuditEvent::query()->where('action', RecordDeposit::AUDIT)->sole();
    expect($event->subject_id)->toBe($deposit->id)
        ->and($event->after)->toMatchArray(['receipt_no' => 'DEP-2026-000001', 'amount' => 1_250_000, 'method' => 'bank_transfer', 'student_id' => $pema->student_id]);

    // Cash into cash on hand, with no reference kept.
    $cash = rdRecord($pema->student_id, 500, method: PaymentMethod::Cash, ref: 'typed anyway');
    expect([$cash->bank_ref, $cash->bank_ref_key, $cash->receipt_no])->toBe([null, null, 'DEP-2026-000002'])
        ->and(rdJournal($cash)[0])->toBe(['1010', 'Nu. 500.00', 'Nu. 0.00', null])
        ->and(rdVerify())->toBe([]);
});

it('never shows the deposit as fees owed, as advance, on the fee statement or in the collection reports', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $owedBefore = Outstanding::perStudent();

    rdRecord($pema->student_id);

    $statement = StudentStatement::for(Student::query()->findOrFail($pema->student_id), null, CarbonImmutable::parse('2026-11-15'));
    expect(Outstanding::perStudent())->toEqual($owedBefore)
        ->and(Outstanding::perStudent()[$pema->student_id]->format())->toBe('Nu. 14,000.00')
        ->and(Outstanding::advancePerStudent())->toBe([])
        ->and(app(PartyBalances::class)->balances('fees.advance', PartyKind::Student))->toBe([])
        ->and(array_filter($statement->rows, fn (StatementRow $row): bool => str_contains((string) $row->reference, 'DEP-') || $row->credit->chhetrum === 1_250_000))->toBe([])
        ->and([$statement->receivable->format(), $statement->advance->format(), $statement->difference->format()])->toBe(['Nu. 14,000.00', 'Nu. 0.00', 'Nu. 0.00'])
        ->and(FeeCollections::receiptsOn(CarbonImmutable::parse('2026-03-12'))->count())->toBe(0)
        ->and(FeeCollections::recordedBy(CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-11-15'))['method'])->toBe([])
        ->and(DB::table('document_counters')->where('counter_key', 'receipt')->count())->toBe(0)
        // Nothing billed: no charge was written.
        ->and(DB::table('fee_charges')->count())->toBe(1);
});

it('numbers deposits from their own gapless counter per financial year, apart from RCT receipts', function (): void {
    ['pema' => $pema, 'section' => $section] = FeePayments::school();
    $karma = FeeEnrolments::enrol($section, 'Karma');

    $first = rdRecord($pema->student_id, ref: 'BT-1');
    $payment = FeePayments::record([[$pema->student_id, 14_000]], ref: 'MB-1');
    $second = rdRecord($karma->student_id, ref: 'BT-2');
    // A refusal takes no number.
    expect(refusedWith(fn () => rdRecord($karma->student_id, 0, ref: 'BT-3')))->toBe('amount|fees.deposit.amount_positive');
    $third = rdRecord($karma->student_id, 1, ref: 'BT-4');

    expect([$first->receipt_no, $second->receipt_no, $third->receipt_no])->toBe(['DEP-2026-000001', 'DEP-2026-000002', 'DEP-2026-000003'])
        ->and($payment->receipt_no)->toBe('RCT-2026-000001')
        ->and(app(Numbering::class)->issued('deposit', '2026'))->toBe(3)
        ->and(app(Numbering::class)->issued('receipt', '2026'))->toBe(1);
});

it('refuses an amount of nothing, a date in the future or before the switch-over, cash into a bank account, and a transfer with no journal number', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $s = $pema->student_id;

    expect(refusedWith(fn () => rdRecord($s, 0)))->toBe('amount|fees.deposit.amount_positive')
        ->and(refusedWith(fn () => rdRecord($s, on: '2026-11-16')))->toBe('received_on|fees.deposit.date_in_future')
        ->and(refusedWith(fn () => rdRecord($s, on: '2026-02-28')))->toBe('received_on|fees.deposit.before_switch_over')
        ->and(refusedWith(fn () => rdRecord($s, method: PaymentMethod::Cash, account: FeePayments::account('1100'))))->toBe('deposit_account_id|fees.deposit.deposit_account_kind')
        ->and(refusedWith(fn () => rdRecord($s, account: FeePayments::account('1010'))))->toBe('deposit_account_id|fees.deposit.deposit_account_kind')
        ->and(refusedWith(fn () => rdRecord($s, account: FeePayments::account('4010'))))->toBe('deposit_account_id|fees.deposit.deposit_account_invalid')
        ->and(refusedWith(fn () => rdRecord($s, ref: null)))->toBe('bank_ref|fees.deposit.reference_required')
        ->and(refusedWith(fn () => rdRecord($s, ref: ' - ')))->toBe('bank_ref|fees.deposit.reference_required')
        ->and(refusedWith(fn () => rdRecord($s, method: PaymentMethod::Opening)))->toBe('method|fees.deposit.method_invalid')
        ->and(refusedWith(fn () => rdRecord($s, id: 'not-a-uuid')))->toBe('form|fees.deposit.id_invalid')
        ->and(FeeDeposit::query()->count())->toBe(0);
});

it('refuses the same journal number on a second standing deposit of the same student into the same account, naming the first receipt, tick or no tick; a cheque number never refuses', function (): void {
    ['pema' => $pema, 'accountant' => $accountant] = FeePayments::school();
    $first = rdRecord($pema->student_id, ref: 'bt 50-01');

    $refused = null;
    try {
        rdRecord($pema->student_id, ref: 'BT5001', same: true);
    } catch (FieldError $e) {
        $refused = $e;
    }
    expect([$refused?->field, $refused?->messageKey])->toBe(['bank_ref', 'fees.deposit.reference_used'])
        ->and($refused?->replace)->toBe(['receipt' => 'DEP-2026-000001', 'date' => '12 Mar 2026', 'students' => 'Pema Dorji', 'amount' => 'Nu. 12,500.00', 'recorder' => $accountant->display_name])
        ->and(refusedWith(fn () => rdRecord($pema->student_id, ref: 'BT5001')))->toBe('bank_ref|fees.deposit.reference_used')
        ->and(FeeDeposit::query()->pluck('id')->all())->toBe([$first->id]);

    // Into another account the number is that account's own; a cheque number is never refused.
    $other = app(AddBankAccount::class)->handle('Bhutan National Bank');
    expect(rdRecord($pema->student_id, 1, account: $other->id, ref: 'BT-5001')->bank_ref_key)->toBe('BT5001');
    $a = rdRecord($pema->student_id, 1, method: PaymentMethod::Cheque, ref: '004512');
    $b = rdRecord($pema->student_id, 1, method: PaymentMethod::Cheque, ref: '004512');
    expect([$a->bank_ref_key, $b->bank_ref_key])->toBe(['004512', '004512']);
});

it('refuses a sibling\'s deposit carrying a journal number already on a brother\'s deposit, then records it once "the same transfer" is ticked', function (): void {
    ['pema' => $pema, 'section' => $section] = FeePayments::school();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    rdRecord($pema->student_id);

    expect(refusedWith(fn () => rdRecord($karma->student_id)))->toBe('bank_ref|fees.deposit.reference_on_deposit')
        ->and(__('fees.deposit.reference_on_deposit', DuplicateReference::depositDetails(FeeDeposit::query()->sole())))->toContain('DEP-2026-000001')->toContain('Pema Dorji');

    $sibling = rdRecord($karma->student_id, same: true);
    expect([$sibling->receipt_no, $sibling->same_transfer, $sibling->bank_ref_key])->toBe(['DEP-2026-000002', true, 'BT5001'])
        ->and(rdVerify())->toBe([]);
});

it('refuses a journal number that is on a standing fee receipt, then records it once "the same transfer" is ticked', function (): void {
    ['pema' => $pema] = FeePayments::school();
    FeePayments::record([[$pema->student_id, 14_000]], ref: 'BT-5001');

    expect(refusedWith(fn () => rdRecord($pema->student_id)))->toBe('bank_ref|fees.deposit.reference_on_receipt')
        ->and(__('fees.deposit.reference_on_receipt', ['receipt' => 'RCT-2026-000001', 'date' => '12 Mar 2026', 'amount' => 'Nu. 14,000.00']))->toContain('The same transfer');

    expect(rdRecord($pema->student_id, same: true)->receipt_no)->toBe('DEP-2026-000001');
    // A voided receipt holds no number.
    $voided = FeePayments::record([[$pema->student_id, 1]], ref: 'BT-6001');
    app(VoidPayment::class)->handle($voided, 'Entered twice');
    expect(rdRecord($pema->student_id, 1, ref: 'BT-6001')->receipt_no)->toBe('DEP-2026-000002');
});

it('refuses a fee payment whose journal number is on a standing deposit until the payment form ticks the same transfer', function (): void {
    ['pema' => $pema] = FeePayments::school();
    rdRecord($pema->student_id);

    // The form's check warns of it, as the kind the tick answers.
    $finding = DuplicateReference::lookup(FeePayments::account(), PaymentMethod::Mbob, 'BT-5001');
    expect($finding->refusal)->toBeNull()
        ->and(array_map(fn (DuplicateWarning $w): array => [$w->kind, $w->document->receipt_no], $finding->warnings))->toBe([[DuplicateWarningKind::Deposit, 'DEP-2026-000001']])
        ->and(DuplicateReference::lookup(FeePayments::account(), PaymentMethod::Cheque, 'BT-5001')->warnings)->toBe([]);

    expect(refusedWith(fn () => FeePayments::record([[$pema->student_id, 14_000]], ref: 'BT-5001')))->toBe('bank_ref|fees.payment.reference_on_deposit');
    $in = FeePayments::input([[$pema->student_id, 14_000]], ref: 'BT-5001');
    $ticked = new RecordPaymentInput($in->id, $in->receivedOn, $in->method, $in->depositAccountId, $in->bankRef, null, null, $in->lines, false, true);
    $payment = app(RecordPayment::class)->handle($ticked);
    expect($payment->receipt_no)->toBe('RCT-2026-000001')
        // The tick leaves its mark on the payment's audit event (B2.2a review F2: a payment has no column for it).
        ->and(AuditEvent::query()->where('action', RecordPayment::AUDIT)->where('subject_id', $payment->id)->sole()->after)->toMatchArray(['same_transfer' => true])
        // The tick is part of what was submitted: the same form without it is another payload.
        ->and(refusedWith(fn () => app(RecordPayment::class)->handle($in)))->toBe('form|fees.payment.changed')
        // A cheque payment is never refused by it.
        ->and(FeePayments::record([[$pema->student_id, 1]], method: PaymentMethod::Cheque, ref: 'BT-5001')->receipt_no)->toBe('RCT-2026-000002');
    $cheque = FeePayment::query()->where('receipt_no', 'RCT-2026-000002')->sole();
    expect(AuditEvent::query()->where('action', RecordPayment::AUDIT)->where('subject_id', $cheque->id)->sole()->after)->toMatchArray(['same_transfer' => false]);
});

it('posts on today\'s date for a closed month when asked, and refuses with fees.deposit.period_closed otherwise', function (): void {
    ['pema' => $pema] = FeePayments::school();
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole());

    expect(refusedWith(fn () => rdRecord($pema->student_id)))->toBe('received_on|fees.deposit.period_closed')
        ->and(FeeDeposit::query()->count())->toBe(0);

    $deposit = rdRecord($pema->student_id, postOnToday: true);
    expect([$deposit->received_on->toDateString(), $deposit->entry_date->toDateString()])->toBe(['2026-03-12', '2026-11-15'])
        ->and(app(SourceJournals::class)->journal(DepositReceived::SOURCE_TYPE, $deposit->id, DepositReceived::EVENT)?->entryDate->toDateString())->toBe('2026-11-15');

    // A date in no month of the books.
    LedgerChart::switchOverOn('2025-06-01');
    expect(refusedWith(fn () => rdRecord($pema->student_id, on: '2025-07-01', ref: 'BT-9')))->toBe('received_on|fees.deposit.period_missing');
    LedgerChart::switchOverOn('2026-03-01');
});

it('returns the deposit already recorded when sent twice, refuses another payload under its id, and refuses a voided one\'s replay', function (): void {
    ['pema' => $pema, 'accountant' => $accountant] = FeePayments::school();
    $in = rdInput($pema->student_id);

    $first = app(RecordDeposit::class)->handle($in);
    $again = app(RecordDeposit::class)->handle($in);
    expect($again->id)->toBe($first->id)
        ->and(FeeDeposit::query()->count())->toBe(1)
        ->and(DB::table('journals')->where('source_type', DepositReceived::SOURCE_TYPE)->count())->toBe(1)
        ->and(AuditEvent::query()->where('action', RecordDeposit::AUDIT)->count())->toBe(1)
        ->and(refusedWith(fn () => rdRecord($pema->student_id, 12_000, id: $in->id)))->toBe('form|fees.deposit.changed')
        ->and(refusedWith(fn () => rdRecord($pema->student_id, id: $in->id, same: true)))->toBe('form|fees.deposit.changed')
        ->and(rdRecord($pema->student_id, 1, ref: 'BT-2')->receipt_no)->toBe('DEP-2026-000002');

    // Voided (the columns a later task's VoidDeposit sets): its form's replay is refused, never answered as recorded.
    ChecksBooksAfterEach::leaveUnchecked('the deposit is voided by hand, with no reversal of its journal');
    $first->markVoided($accountant->id, 'Entered twice')->save();
    expect(refusedWith(fn () => app(RecordDeposit::class)->handle($in)))->toBe('form|fees.deposit.id_voided');
});

it('refuses a student with no enrolment, and makes the fee enrolment of one who has none', function (): void {
    ['section' => $section] = FeePayments::school();

    expect(refusedWith(fn () => rdRecord(Student::factory()->create()->id)))->toBe('student_id|fees.deposit.student_not_enrolled')
        ->and(refusedWith(fn () => rdRecord((string) Str::uuid7())))->toBe('student_id|fees.deposit.student_not_enrolled')
        ->and(refusedWith(fn () => rdRecord('not-a-student')))->toBe('student_id|fees.deposit.student_not_enrolled');

    $karma = FeeEnrolments::enrol($section, 'Karma');
    expect(FeeEnrolment::query()->where('enrolment_id', $karma->id)->exists())->toBeFalse();
    rdRecord($karma->student_id);
    expect(FeeEnrolment::query()->where('enrolment_id', $karma->id)->exists())->toBeTrue()
        ->and(DB::table('fee_charges')->where('student_id', $karma->student_id)->count())->toBe(0);
});

it('refuses with fees.deposit.not_set_up while the school has no fees.deposit mapping', function (): void {
    ['pema' => $pema] = FeePayments::school();
    AccountMapping::query()->where('mapping_key', 'fees.deposit')->sole()->delete();

    expect(refusedWith(fn () => rdRecord($pema->student_id)))->toBe('form|fees.deposit.not_set_up')
        ->and(FeeDeposit::query()->count())->toBe(0)
        ->and(DB::table('document_counters')->where('counter_key', 'deposit')->count())->toBe(0);
});

it('needs fees.deposit.record: the principal, a facilitator and support are refused', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    $in = rdInput($pema->student_id);

    foreach ([Role::Principal, Role::Facilitator, Role::SchoolAdmin] as $role) {
        ActsInSchool::none();
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
        expect(fn () => app(RecordDeposit::class)->handle($in))->toThrow(AuthorizationException::class);
    }
    ActsInSchool::none();
    ActsInSchool::asSupport($school);
    expect(fn () => app(RecordDeposit::class)->handle($in))->toThrow(AuthorizationException::class);
    ActsInSchool::none();
    ActsInSchool::as($school);
    expect(fn () => app(RecordDeposit::class)->handle($in))->toThrow(AuthorizationException::class)
        ->and(FeeDeposit::query()->count())->toBe(0);
});

it('ties deposits held per student to account 2400 in both directions, and finds a deposit whose journal is missing', function (): void {
    ['pema' => $pema, 'section' => $section] = FeePayments::school();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    rdRecord($pema->student_id);
    expect(rdVerify())->toBe([]);

    ChecksBooksAfterEach::leaveUnchecked('the books and the deposits are made to differ on purpose');
    // A balance on 2400 for a student Fees holds nothing for.
    Postings::post(Postings::request([Postings::line('1100', Side::Debit, 100_000), Postings::line('2400', Side::Credit, 100_000, $karma->student_id)], '2026-03-20'));
    expect(rdVerify())->toContain('['.FeesSubledgerChecks::DEPOSIT.'] '.__('fees.verify.deposit_differs', ['student' => $karma->student_id, 'held' => 'Nu. 0.00', 'balance' => 'Nu. 1,000.00']));

    // A deposit with no journal.
    $orphan = FeeDeposit::factory()->create(['student_id' => $pema->student_id, 'deposit_account_id' => FeePayments::account(), 'method' => PaymentMethod::Cash, 'amount' => Money::ngultrum(300)]);
    expect($orphan->id)->not->toBeNull()
        ->and(rdVerify())->toContain('['.FeesSubledgerChecks::DEPOSIT.'] '.__('fees.verify.deposit_differs', ['student' => $pema->student_id, 'held' => 'Nu. 12,800.00', 'balance' => 'Nu. 12,500.00']));
});

it('runs ledger:verify clean in a school with no fees.deposit mapping and no deposit, and reports fees.verify.deposit_not_set_up, without throwing, when a deposit row exists there', function (): void {
    ['pema' => $pema] = FeePayments::school();
    AccountMapping::query()->where('mapping_key', 'fees.deposit')->sole()->delete();
    FeePayments::record([[$pema->student_id, 14_000]]);

    expect(rdVerify())->toBe([]);

    ChecksBooksAfterEach::leaveUnchecked('a deposit row is written where the school has no account for it, on purpose');
    FeeDeposit::factory()->create(['student_id' => $pema->student_id, 'deposit_account_id' => FeePayments::account(), 'method' => PaymentMethod::Cash]);
    expect(rdVerify())->toBe(['['.FeesSubledgerChecks::DEPOSIT.'] '.__('fees.verify.deposit_not_set_up')]);
});

it('takes its locks in the house order: student, fee enrolments, the journal number\'s lock, month, deposit number, journal number', function (): void {
    ['section' => $section] = FeePayments::school();
    // Karma has no fee enrolment yet, so her enrolment is read FOR SHARE before hers is made.
    $karma = FeeEnrolments::enrol($section, 'Karma');

    // A listener cannot be removed again: only what it saw while the deposit was recorded is read.
    $seen = [];
    DB::listen(function (QueryExecuted $query) use (&$seen): void {
        if (preg_match('/for (key share|share|update)\s*$/', $query->sql, $match) === 1 && preg_match('/from "(\w+)"/', $query->sql, $table) === 1) {
            $seen[] = "{$table[1]} {$match[1]}";
        } elseif (str_contains($query->sql, 'pg_advisory_xact_lock') && is_string($query->bindings[0] ?? null) && str_starts_with($query->bindings[0], 'fees_bank_ref:')) {
            $seen[] = 'bank reference';
        } elseif (str_contains($query->sql, 'insert into document_counters')) {
            $counter = $query->bindings[2] ?? null;
            $seen[] = 'counter '.(is_string($counter) ? $counter : '?');
        }
    });
    rdRecord($karma->student_id);
    $recorded = $seen;

    $locks = [];
    foreach ($recorded as $lock) {
        if (end($locks) !== $lock) {
            $locks[] = $lock;
        }
    }
    // The Poster takes the month again, held already, before the journal's number (no new lock).
    // The journal number's lock (step 6a, B2.2a review F1) after the fee enrolments, before the month.
    expect($locks)->toBe(['students key share', 'enrolments share', 'fee_enrolments update', 'bank reference', 'fiscal_periods share', 'counter deposit', 'fiscal_periods share', 'counter journal']);
});

it('offers "the same transfer" on the payment form when the journal number is on a deposit, and records the payment once it is ticked', function (): void {
    ['pema' => $pema] = FeePayments::school();
    rdRecord($pema->student_id);

    $screen = Livewire::test(Record::class);
    $screen->call('choose', $pema->student_id);
    $screen->set('method', PaymentMethod::Mbob->value);
    $screen->set('receivedOn', '2026-03-12');
    $screen->set('bankRef', 'BT-5001');
    $screen->call('checkReference');
    $screen->assertHasNoErrors();
    $screen->assertSet('offerSameTransfer', true);
    $screen->assertSee(__('fees.payments.record.same_transfer'));
    $screen->assertSee('DEP-2026-000001');

    // Saved without the tick: refused on the number.
    $screen->call('save');
    $screen->assertHasErrors('bankRef');
    expect(FeePayment::query()->count())->toBe(0);

    $screen->set('sameTransfer', true);
    $screen->call('save');
    $screen->assertHasNoErrors();
    expect(FeePayment::query()->sole()->bank_ref_key)->toBe('BT5001');

    // Another number takes the tick away again.
    $screen = Livewire::test(Record::class);
    $screen->call('choose', $pema->student_id);
    $screen->set('bankRef', 'BT-5001');
    $screen->call('checkReference');
    $screen->set('sameTransfer', true);
    // The number edited (B2.2a review F3): the tick goes at once, before the field is left and checked again.
    $screen->set('bankRef', 'BT-5001 ');
    $screen->assertSet('offerSameTransfer', false);
    $screen->assertSet('sameTransfer', false);
    $screen->set('bankRef', 'MB-9');
    $screen->call('checkReference');
    $screen->assertSet('offerSameTransfer', false);
    $screen->assertSet('sameTransfer', false);
    $screen->assertDontSee(__('fees.payments.record.same_transfer'));
});
