<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\Input\RecordPaymentInput;
use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\DuplicateBankReference;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Ledger\Actions\AddBankAccount;
use App\Modules\Ledger\Actions\ArchiveAccount;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Settings\Models\SchoolSetting;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\LedgerChart;
use Tests\Support\LockOrder;

/*
 * Recording a payment (design 3.6, 3.8, 5.2 to 5.5; D14 to D19): one amount, one receipt and one journal, split by
 * student, settling the oldest charges first, the rest held as advance; the same bank journal number refused on the
 * same receiving account; a double submit returning the first.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * The payment's journal as [account code, debit, credit, student], in line order.
 *
 * @return list<array{string, string, string, string|null}>
 */
function rpJournal(FeePayment $payment): array
{
    $journal = app(SourceJournals::class)->journal(PaymentRecorded::SOURCE_TYPE, $payment->id, PaymentRecorded::EVENT);

    return array_values(JournalLine::query()->where('journal_id', $journal?->id)->with('account:id,code')->orderBy('line_no')->get()
        ->map(fn (JournalLine $line): array => [$line->account->code ?? '', $line->debit_amount->format(), $line->credit_amount->format(), $line->party_id])->all());
}

/**
 * What is owed on each of the student's charges, in the order issued.
 *
 * @return list<string>
 */
function rpOwed(Enrolment $enrolment): array
{
    $charges = FeeCharge::query()->where('student_id', $enrolment->student_id)->orderBy('issued_on')->orderBy('id')->get();
    $owed = Outstanding::of($charges);

    return array_values($charges->map(fn (FeeCharge $charge): string => $owed[$charge->id]->format())->all());
}

it('splits one payment across siblings', function (): void {
    ['pema' => $pema, 'accountant' => $accountant, 'section' => $section] = FeePayments::school();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-03-01');

    // One transfer of Nu. 28,000 for both children (D17): one payment, one receipt, a line each.
    $payment = FeePayments::record([[$pema->student_id, 14_000], [$karma->student_id, 14_000]]);

    expect($payment->receipt_no)->toBe('RCT-2026-000001')
        ->and($payment->amount->format())->toBe('Nu. 28,000.00')
        ->and([$payment->received_on->toDateString(), $payment->entry_date->toDateString(), $payment->method, $payment->bank_ref, $payment->bank_ref_key])
        ->toEqual(['2026-03-12', '2026-03-12', PaymentMethod::Mbob, 'MB-1001', 'MB1001'])
        ->and($payment->recorded_by_user_id)->toBe($accountant->id)
        ->and(FeePaymentLine::query()->where('fee_payment_id', $payment->id)->orderBy('student_id')->get()->map(fn (FeePaymentLine $line): array => [$line->student_id, $line->amount->format()])->all())
        ->toEqual(collect([[$pema->student_id, 'Nu. 14,000.00'], [$karma->student_id, 'Nu. 14,000.00']])->sortBy(0)->values()->all())
        // Each child's March tuition settled, at receipt, on the day the books see the money.
        ->and(FeeAllocation::query()->get()->map(fn (FeeAllocation $a): array => [$a->charge->student_id, $a->amount->format(), $a->at_receipt, $a->allocated_on->toDateString(), $a->by_user_id])->sortBy(0)->values()->all())
        ->toEqual(collect([[$pema->student_id, 'Nu. 14,000.00', true, '2026-03-12', $accountant->id], [$karma->student_id, 'Nu. 14,000.00', true, '2026-03-12', $accountant->id]])->sortBy(0)->values()->all())
        ->and(rpOwed($pema))->toBe(['Nu. 0.00'])
        ->and(rpOwed($karma))->toBe(['Nu. 0.00'])
        // One journal: the bank's one line of the whole, and each child's receivable.
        ->and(rpJournal($payment))->toBe([
            ['1100', 'Nu. 28,000.00', 'Nu. 0.00', null],
            ['1200', 'Nu. 0.00', 'Nu. 14,000.00', $payment->lines()->orderBy('id')->first()?->student_id],
            ['1200', 'Nu. 0.00', 'Nu. 14,000.00', $payment->lines()->orderBy('id')->skip(1)->first()?->student_id],
        ])
        ->and(app(PartyBalances::class)->balances('fees.receivable', PartyKind::Student))->toBe([]);

    // Audited once, by name, with the receipt.
    $event = AuditEvent::query()->where('action', RecordPayment::AUDIT)->sole();
    expect($event->subject_id)->toBe($payment->id)
        ->and($event->after)->toMatchArray(['receipt_no' => 'RCT-2026-000001', 'amount' => 2_800_000, 'method' => 'mbob', 'students' => 2, 'advance' => 0]);
});

it('an overpayment becomes advance', function (): void {
    ['pema' => $pema, 'section' => $section] = FeePayments::school();

    // Nu. 20,000 for a Nu. 14,000 charge: the charge settled, Nu. 6,000 held in advance (D16).
    $payment = FeePayments::record([[$pema->student_id, 20_000]]);

    expect(rpOwed($pema))->toBe(['Nu. 0.00'])
        ->and(Outstanding::advancePerStudent())->toEqual([$pema->student_id => Money::ngultrum(6_000)])
        ->and(rpJournal($payment))->toBe([
            ['1100', 'Nu. 20,000.00', 'Nu. 0.00', null],
            ['1200', 'Nu. 0.00', 'Nu. 14,000.00', $pema->student_id],
            ['2100', 'Nu. 0.00', 'Nu. 6,000.00', $pema->student_id],
        ])
        ->and(app(PartyBalances::class)->balance('fees.advance', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 6,000.00');

    // A part payment settles part (D14), and a payment with nothing due is all advance.
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-03-01');
    FeePayments::record([[$karma->student_id, 5_000]], ref: 'MB-1002');
    FeePayments::record([[$pema->student_id, 1_000]], ref: 'MB-1003');
    expect(rpOwed($karma))->toBe(['Nu. 9,000.00'])
        ->and(Outstanding::advancePerStudent())->toEqual([$pema->student_id => Money::ngultrum(7_000)]);
});

it('allocates oldest due first across the student\'s charges, or as the clerk split it', function (): void {
    ['pema' => $pema] = FeePayments::school();
    FeeDues::generate($pema, '2026-04-01');
    [$march, $april] = FeeCharge::query()->orderBy('due_on')->get()->all();

    // Nu. 20,000: March whole, then Nu. 6,000 of April.
    FeePayments::record([[$pema->student_id, 20_000]]);
    expect(rpOwed($pema))->toBe(['Nu. 0.00', 'Nu. 8,000.00']);

    // The clerk puts Nu. 3,000 of the next one on April and keeps Nu. 2,000 in advance.
    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(5_000), [['chargeId' => $april->id, 'amount' => Money::ngultrum(3_000)]])], ref: 'MB-1002');
    expect(rpOwed($pema))->toBe(['Nu. 0.00', 'Nu. 5,000.00'])
        ->and(Outstanding::advancePerStudent())->toEqual([$pema->student_id => Money::ngultrum(2_000)]);

    // A split over what is still owed is refused, and nothing is written, no receipt number either.
    $over = new PaymentLineInput($pema->student_id, Money::ngultrum(9_000), [['chargeId' => $april->id, 'amount' => Money::ngultrum(6_000)]]);
    expect(refusedWith(fn () => FeePayments::record([$over], ref: 'MB-1003')))->toBe('lines.0.allocation|fees.payment.split_over_outstanding')
        ->and(refusedWith(fn () => FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(1_000), [['chargeId' => $march->id, 'amount' => Money::ngultrum(1_000)]])], ref: 'MB-1003')))
        ->toBe('lines.0.allocation|fees.payment.split_not_open')
        ->and(FeePayment::query()->count())->toBe(2)
        ->and(FeePayments::record([[$pema->student_id, 100]], ref: 'MB-1004')->receipt_no)->toBe('RCT-2026-000003');
});

it('the same journal number on the same account is refused with the first receipt', function (): void {
    ['pema' => $pema, 'accountant' => $accountant, 'section' => $section] = FeePayments::school();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $first = FeePayments::record([[$pema->student_id, 14_000]], ref: 'mb 10-01');

    // Typed another way, for another child: the same number on the same account (D18), shown with the first receipt.
    try {
        FeePayments::record([[$karma->student_id, 14_000]], ref: ' MB1001 ');
        $refusal = null;
    } catch (DuplicateBankReference $e) {
        $refusal = $e;
    }

    expect($refusal?->field)->toBe('bank_ref')
        ->and($refusal?->messageKey)->toBe('fees.payment.duplicate_reference')
        ->and($refusal?->existing->id)->toBe($first->id)
        ->and($refusal?->replace)->toBe(['receipt' => 'RCT-2026-000001', 'date' => '12 Mar 2026', 'students' => 'Pema Dorji', 'amount' => 'Nu. 14,000.00', 'recorder' => $accountant->display_name])
        ->and($refusal?->message())->toContain('RCT-2026-000001')
        // Nothing written, and no receipt number taken.
        ->and(FeePayment::query()->count())->toBe(1)
        ->and(FeePayments::record([[$karma->student_id, 14_000]], ref: 'MB-1002')->receipt_no)->toBe('RCT-2026-000002');

    // The same number into another account is that account's own (the index is per receiving account).
    $other = app(AddBankAccount::class)->handle('Bhutan National Bank');
    expect(FeePayments::record([[$karma->student_id, 1_000]], account: $other->id, ref: 'MB-1001')->bank_ref_key)->toBe('MB1001');
});

it('the same cheque number on the same account is recorded, not refused', function (): void {
    ['pema' => $pema, 'section' => $section] = FeePayments::school();
    $karma = FeeEnrolments::enrol($section, 'Karma');

    // Two payers' cheque books can carry one number (R6): both recorded (C7b warns).
    $a = FeePayments::record([[$pema->student_id, 14_000]], method: PaymentMethod::Cheque, ref: '004512');
    $b = FeePayments::record([[$karma->student_id, 14_000]], method: PaymentMethod::Cheque, ref: '004512');

    expect([$a->bank_ref_key, $b->bank_ref_key])->toBe(['004512', '004512'])
        ->and([$a->receipt_no, $b->receipt_no])->toBe(['RCT-2026-000001', 'RCT-2026-000002']);

    // A cheque number does not block an mBoB journal number that reads the same either way.
    expect(FeePayments::record([[$karma->student_id, 1]], ref: '004512')->receipt_no)->toBe('RCT-2026-000003');
});

it('a double submit returns the same receipt', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $in = FeePayments::input([[$pema->student_id, 20_000]], payer: 'Dechen Dorji');

    $first = app(RecordPayment::class)->handle($in);
    $again = app(RecordPayment::class)->handle($in);

    // The stored payment comes back: one payment, one receipt, one journal, no number taken.
    expect($again->id)->toBe($first->id)
        ->and($again->receipt_no)->toBe('RCT-2026-000001')
        ->and(FeePayment::query()->count())->toBe(1)
        ->and(FeeAllocation::query()->count())->toBe(1)
        ->and(DB::table('journals')->where('source_type', PaymentRecorded::SOURCE_TYPE)->count())->toBe(1)
        ->and(AuditEvent::query()->where('action', RecordPayment::AUDIT)->count())->toBe(1)
        ->and(FeePayments::record([[$pema->student_id, 1]], ref: 'MB-1002')->receipt_no)->toBe('RCT-2026-000002');
});

it('refuses a changed payload under the same form id', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $id = (string) Str::uuid7();
    FeePayments::record([[$pema->student_id, 14_000]], id: $id);

    // The same form id with another amount, another number or another date: refused, the first left as it was.
    expect(refusedWith(fn () => FeePayments::record([[$pema->student_id, 15_000]], id: $id)))->toBe('form|fees.payment.changed')
        ->and(refusedWith(fn () => FeePayments::record([[$pema->student_id, 14_000]], id: $id, ref: 'MB-1002')))->toBe('form|fees.payment.changed')
        ->and(refusedWith(fn () => FeePayments::record([[$pema->student_id, 14_000]], id: $id, on: '2026-03-13')))->toBe('form|fees.payment.changed')
        ->and(FeePayment::query()->sole()->amount->format())->toBe('Nu. 14,000.00');
});

it('a replay of a voided payment\'s form is refused, never answered as recorded (phase E review I4)', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $in = FeePayments::input([[$pema->student_id, 20_000]], payer: 'Dechen Dorji');
    $first = app(RecordPayment::class)->handle($in);
    app(VoidPayment::class)->handle($first, 'Entered twice');

    // The same form sent again: refused with words that say it was voided, and nothing new is recorded.
    expect(refusedWith(fn () => app(RecordPayment::class)->handle($in)))->toBe('form|fees.payment.id_voided')
        ->and(__('fees.payment.id_voided'))->not->toBe('fees.payment.id_voided')
        ->and(FeePayment::query()->count())->toBe(1)
        ->and(DB::table('journals')->where('source_type', PaymentRecorded::SOURCE_TYPE)->count())->toBe(2);
});

it('refuses a future date and a date before the switch-over date', function (): void {
    ['pema' => $pema] = FeePayments::school();

    // Today in Thimphu is 15 November 2026; the books start on 1 March 2026 (D19).
    expect(refusedWith(fn () => FeePayments::record([[$pema->student_id, 14_000]], on: '2026-11-16')))->toBe('received_on|fees.payment.date_in_future')
        ->and(refusedWith(fn () => FeePayments::record([[$pema->student_id, 14_000]], on: '2026-02-28')))->toBe('received_on|fees.payment.before_switch_over')
        ->and(FeePayments::record([[$pema->student_id, 14_000]], on: '2026-11-15')->entry_date->toDateString())->toBe('2026-11-15')
        ->and(FeePayments::record([[$pema->student_id, 1]], on: '2026-03-01', ref: 'MB-1002')->receipt_no)->toBe('RCT-2026-000002');
});

it('refuses a deposit account that is not a money account', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $archived = app(AddBankAccount::class)->handle('Closed account');
    app(ArchiveAccount::class)->handle($archived);

    // Tuition fees (income), Fees receivable (a control account), an archived bank account, none at all.
    foreach (['4010', '1200'] as $code) {
        expect(refusedWith(fn () => FeePayments::record([[$pema->student_id, 14_000]], account: FeePayments::account($code))))->toBe('deposit_account_id|fees.payment.deposit_account_invalid');
    }
    expect(refusedWith(fn () => FeePayments::record([[$pema->student_id, 14_000]], account: $archived->id)))->toBe('deposit_account_id|fees.payment.deposit_account_invalid')
        ->and(refusedWith(fn () => app(RecordPayment::class)->handle(new RecordPaymentInput((string) Str::uuid7(), CarbonImmutable::parse('2026-03-12'), PaymentMethod::Cash, null, null, null, null, [new PaymentLineInput($pema->student_id, Money::ngultrum(1))]))))
        ->toBe('deposit_account_id|fees.payment.deposit_account_required')
        ->and(FeePayment::query()->count())->toBe(0);

    // Cash into cash on hand is recorded, with no reference kept.
    $cash = FeePayments::record([[$pema->student_id, 14_000]], method: PaymentMethod::Cash, account: FeePayments::account('1010'), ref: 'typed anyway');
    expect([$cash->bank_ref, $cash->bank_ref_key])->toBe([null, null])
        ->and(rpJournal($cash)[0])->toBe(['1010', 'Nu. 14,000.00', 'Nu. 0.00', null]);
});

it('refuses a payment with no reference, no line, nothing paid, a student twice or an opening credit', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $s = $pema->student_id;

    expect(refusedWith(fn () => FeePayments::record([[$s, 14_000]], ref: null)))->toBe('bank_ref|fees.payment.reference_required')
        ->and(refusedWith(fn () => FeePayments::record([[$s, 14_000]], ref: ' - - ')))->toBe('bank_ref|fees.payment.reference_required')
        ->and(refusedWith(fn () => FeePayments::record([[$s, 14_000]], method: PaymentMethod::BankTransfer, ref: '')))->toBe('bank_ref|fees.payment.reference_required')
        ->and(refusedWith(fn () => FeePayments::record([[$s, 14_000]], ref: str_repeat('9', 256))))->toBe('bank_ref|fees.payment.reference_invalid')
        ->and(refusedWith(fn () => FeePayments::record([])))->toBe('lines|fees.payment.no_lines')
        ->and(refusedWith(fn () => FeePayments::record([[$s, 0]])))->toBe('lines.0.amount|fees.payment.line_amount_required')
        ->and(refusedWith(fn () => FeePayments::record([[$s, 1], [$s, 2]])))->toBe('lines.1.student_id|fees.payment.student_twice')
        ->and(refusedWith(fn () => FeePayments::record([[$s, 1]], method: PaymentMethod::Opening)))->toBe('method|fees.payment.method_invalid')
        ->and(refusedWith(fn () => FeePayments::record([[$s, 1]], id: 'not-a-uuid')))->toBe('form|fees.payment.id_invalid')
        ->and(refusedWith(fn () => FeePayments::record([[(string) Str::uuid7(), 1]])))->toBe('lines|fees.payment.student_unknown')
        ->and(refusedWith(fn () => FeePayments::record([[$s, 1], ['not-a-student-id', 1]])))->toBe('lines.1.student_id|fees.payment.student_unknown')
        ->and(refusedWith(fn () => app(RecordPayment::class)->handle(FeePayments::input([[$s, 1]], payer: str_repeat('a', 256)))))->toBe('payer_name|fees.payment.payer_name_invalid')
        ->and(refusedWith(fn () => app(RecordPayment::class)->handle(FeePayments::input([[$s, 1]], note: str_repeat('a', 2001)))))->toBe('note|fees.payment.note_invalid')
        ->and(refusedWith(fn () => FeePayments::record([[$s, 1], [Student::factory()->create()->id, 1]])))->toBe('lines.1.student_id|fees.payment.student_not_enrolled')
        ->and(FeePayment::query()->count())->toBe(0);
});

it('a support session cannot record a payment', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    $in = FeePayments::input([[$pema->student_id, 14_000]]);

    // Support (Review Focus 9), and every role but the accountant's (D33).
    ActsInSchool::none();
    ActsInSchool::asSupport($school);
    expect(fn () => app(RecordPayment::class)->handle($in))->toThrow(AuthorizationException::class);
    foreach ([Role::Principal, Role::SchoolAdmin, Role::Facilitator] as $role) {
        ActsInSchool::none();
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
        expect(fn () => app(RecordPayment::class)->handle($in))->toThrow(AuthorizationException::class);
    }
    ActsInSchool::none();
    ActsInSchool::as($school);
    expect(fn () => app(RecordPayment::class)->handle($in))->toThrow(AuthorizationException::class)
        ->and(FeePayment::query()->count())->toBe(0);
});

it('makes the fee enrolment of a student who has none, and holds the money in advance', function (): void {
    ['pema' => $pema, 'section' => $section] = FeePayments::school();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    expect(FeeEnrolment::query()->where('enrolment_id', $karma->id)->exists())->toBeFalse();

    FeePayments::record([[$karma->student_id, 5_000]]);

    expect(FeeEnrolment::query()->where('enrolment_id', $karma->id)->exists())->toBeTrue()
        ->and(Outstanding::advancePerStudent())->toEqual([$karma->student_id => Money::ngultrum(5_000)]);
});

it('takes its locks in the plan\'s order: students, enrolments, fee enrolments, the month', function (): void {
    ['pema' => $pema, 'section' => $section] = FeePayments::school();
    // Karma has no fee enrolment yet, so her enrolment is read FOR SHARE before hers is made.
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $locks = LockOrder::record(fn () => FeePayments::record([[$pema->student_id, 14_000], [$karma->student_id, 1_000]]));

    // The counters and the triggers' own locks (the charge's fee enrolment, the payment row) are not in the query log.
    // The journal number's lock (step 6a, B2.2a review F1) comes after the fee enrolments and before the month.
    expect($locks)->toBe(['students key share', 'enrolments share', 'fee_enrolments update', 'bank reference', 'fiscal_periods share']);
});

it('refuses, on the student, a payment its fee enrolment cannot yet be made for', function (): void {
    ['pema' => $pema, 'section' => $section] = FeePayments::school();
    // Karma's newest enrolment is in 2027, whose fee calendar is not made yet.
    $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
    $karma = Student::factory()->create(['first_name' => 'Karma', 'last_name' => 'Dorji']);
    app(EnrolStudent::class)->handle($karma, sectionIn($next, SchoolClass::query()->where('name', 'V')->sole(), 'A'), CarbonImmutable::parse('2027-03-01'));

    expect(refusedWith(fn () => FeePayments::record([[$pema->student_id, 1], [$karma->id, 1_000]])))->toBe('lines.1.student_id|fees.payment.no_fee_calendar');

    // Before fees are started there is no start month to bill from.
    $dawa = FeeEnrolments::enrol($section, 'Dawa');
    SchoolSetting::query()->where('key', 'fees.start_month')->delete();
    expect(refusedWith(fn () => FeePayments::record([[$dawa->student_id, 1_000]])))->toBe('lines.0.student_id|fees.payment.fees_not_started')
        ->and(FeePayment::query()->count())->toBe(0);
});

it('takes each method only into its kind of money account', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $s = $pema->student_id;
    [$bank, $cash, $petty] = [FeePayments::account('1100'), FeePayments::account('1010'), FeePayments::account('1020')];

    // A transfer or a cheque into a bank account; cash into cash on hand; petty cash never takes fees.
    foreach ([PaymentMethod::Mbob, PaymentMethod::Mpay, PaymentMethod::BankTransfer, PaymentMethod::Cheque] as $method) {
        expect(refusedWith(fn () => FeePayments::record([[$s, 1]], method: $method, account: $cash)))->toBe('deposit_account_id|fees.payment.deposit_account_kind')
            ->and(refusedWith(fn () => FeePayments::record([[$s, 1]], method: $method, account: $petty)))->toBe('deposit_account_id|fees.payment.deposit_account_kind');
    }
    expect(refusedWith(fn () => FeePayments::record([[$s, 1]], method: PaymentMethod::Cash, account: $bank)))->toBe('deposit_account_id|fees.payment.deposit_account_kind')
        ->and(refusedWith(fn () => FeePayments::record([[$s, 1]], method: PaymentMethod::Cash, account: $petty)))->toBe('deposit_account_id|fees.payment.deposit_account_kind')
        ->and(FeePayment::query()->count())->toBe(0);

    $ref = 0;
    foreach ([PaymentMethod::Mbob, PaymentMethod::Mpay, PaymentMethod::BankTransfer, PaymentMethod::Cheque] as $method) {
        expect(FeePayments::record([[$s, 1]], method: $method, account: $bank, ref: 'REF-'.++$ref)->deposit_account_id)->toBe($bank);
    }
    expect(FeePayments::record([[$s, 1]], method: PaymentMethod::Cash, account: $cash)->deposit_account_id)->toBe($cash);
});

it('refuses a payment while Books setup is not complete', function (): void {
    ['pema' => $pema] = FeePayments::school();
    LedgerChart::switchOverOn(null);

    expect(refusedWith(fn () => FeePayments::record([[$pema->student_id, 1]])))->toBe('form|ledger.books.not_set_up');
    LedgerChart::switchOverOn('2026-03-01');
});

it('settles a student\'s charges oldest due first across their years', function (): void {
    ['pema' => $pema] = FeePayments::school();
    FeeDues::generate($pema, '2026-04-01');
    // A charge of Pema's next year (an enrolment with its fee enrolment), made and posted now, due 25 November 2026.
    $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
    $later = Enrolment::factory()->create(['student_id' => $pema->student_id, 'academic_year_id' => $next->id, 'class_id' => $pema->class_id, 'joined_on' => '2027-03-01']);
    FeeEnrolment::factory()->create(['enrolment_id' => $later->id, 'billing_from' => '2027-03-01', 'billing_to' => '2028-02-29']);
    $other = FeeCharge::factory()->create(['enrolment_id' => $later->id, 'fee_head_id' => FeeDues::head('ADM')->id, 'amount' => Money::ngultrum(5_000), 'issued_on' => '2026-11-15', 'due_on' => '2026-11-25']);
    DB::transaction(fn () => app(Poster::class)->post(ChargeIssued::request($other->id, $pema->student_id, FeeDues::head('ADM')->income_account_id, Money::ngultrum(5_000), CarbonImmutable::parse('2026-11-15'), 'Admission')));

    // Nu. 30,000: March and April of 2026 whole, then Nu. 2,000 of next year's charge.
    FeePayments::record([[$pema->student_id, 30_000]], on: '2026-11-15');

    expect(rpOwed($pema))->toBe(['Nu. 0.00', 'Nu. 0.00', 'Nu. 3,000.00']);
});

it('a deposit account a payment was paid into is in use, so the ledger will not archive it', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $other = app(AddBankAccount::class)->handle('Bhutan National Bank');
    FeePayments::record([[$pema->student_id, 14_000]], account: $other->id);

    expect(refusedWith(fn () => app(ArchiveAccount::class)->handle($other)))->toBe('account|ledger.account.in_use');
});
