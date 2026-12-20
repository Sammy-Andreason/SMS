<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\Input\RecordDepositInput;
use App\Modules\Fees\Actions\RecordDeposit;
use App\Modules\Fees\Actions\RecordOpeningArrears;
use App\Modules\Fees\Actions\RecordOpeningCredit;
use App\Modules\Fees\Actions\RecordOpeningDeposit;
use App\Modules\Fees\Actions\VoidDeposit;
use App\Modules\Fees\DepositKind;
use App\Modules\Fees\Livewire\OpeningBalances;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\PeriodKind;
use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Queries\DepositsHeld;
use App\Modules\Fees\Queries\FeeCollections;
use App\Modules\Fees\Reports\FeeReports;
use App\Modules\Ledger\Actions\PostOpeningJournal;
use App\Modules\Ledger\Actions\SaveOpeningFigures;
use App\Modules\Ledger\Calculation\OpeningCheck;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Queries\OpeningReads;
use App\Modules\Ledger\Support\SecurityDepositsAccount;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\LedgerChart;
use Tests\Support\LockOrder;
use Tests\Support\Money\FeeDocumentChecks;
use Tests\Support\Periods;

/*
 * Opening deposits (pilot plan B2.3; spec 4.1 to 4.3): a security deposit the school already held for a student in
 * the old books on the switch-over date, entered per student as opening arrears and credits are. A `fee_deposits` row
 * of kind and method `opening`, into no money account, numbered from the opening counter (OPN-), posted P25 (Opening
 * balance equity against Security deposits held for the student) in an opening journal on the switch-over date.
 * fees.setup.manage; locked once the switch-over month is closed; one standing opening deposit a student, beside any
 * opening arrears or credit.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * FeePayments::school() (switched over on 1 March 2026, the accountant signed in) with Karma and Sonam enrolled from
 * March.
 *
 * @return array{school: School, section: Section, pema: Enrolment, karma: Enrolment, sonam: Enrolment}
 */
function odSchool(): array
{
    ['school' => $school, 'section' => $section, 'pema' => $pema] = FeePayments::school();

    return ['school' => $school, 'section' => $section, 'pema' => $pema, 'karma' => FeeEnrolments::enrol($section, 'Karma'), 'sonam' => FeeEnrolments::enrol($section, 'Sonam')];
}

function odDeposit(string $studentId, int $ngultrum = 12_500): FeeDeposit
{
    return app(RecordOpeningDeposit::class)->handle($studentId, Money::ngultrum($ngultrum));
}

/**
 * The lines of the journal posted for $deposit under $event, as [account code, debit, credit, party].
 *
 * @return list<array{string, string, string, string|null}>
 */
function odLines(FeeDeposit $deposit, string $event = DepositReceived::EVENT): array
{
    $journal = Journal::query()->where('source_type', DepositReceived::SOURCE_TYPE)->where('source_id', $deposit->id)->where('source_event', $event)->sole();
    $codes = array_flip(array_map(fn ($account): string => $account->id, LedgerChart::byCode()));

    return array_values(JournalLine::query()->where('journal_id', $journal->id)->orderBy('line_no')->get()
        ->map(fn (JournalLine $line): array => [(string) $codes[$line->account_id], $line->debit_amount->format(), $line->credit_amount->format(), $line->party_id])->all());
}

function odHeld(string $studentId): string
{
    return app(PartyBalances::class)->balance(DepositReceived::HELD, PartyKind::Student, $studentId)->format();
}

/**
 * Twenty students enrolled in $section, as the pilot school's deposit register might list them.
 *
 * @return list<Enrolment>
 */
function odTwenty(Section $section): array
{
    return array_map(fn (int $n): Enrolment => FeeEnrolments::enrol($section, "Learner{$n}"), range(1, 20));
}

/**
 * What the opening check shows for 2400: [typed, system, difference], each debit less credit.
 *
 * @return array{string, string, string}
 */
function odCheck2400(): array
{
    $system = OpeningReads::system();
    $id = LedgerChart::account('2400')->id;
    foreach (OpeningCheck::rows(OpeningReads::typed(OpeningReads::figures(), $system)['typed'], $system) as $row) {
        if ($row['account_id'] === $id) {
            return [$row['typed']->format(), $row['system']->format(), $row['difference']->format()];
        }
    }

    throw new LogicException('2400 is not in the opening check.');
}

it('enters an opening deposit of Nu. 12,500: an OPN number, Opening balance equity debited and Security deposits held credited for the student, dated the switch-over date', function (): void {
    ['karma' => $karma, 'sonam' => $sonam] = odSchool();

    $deposit = odDeposit($karma->student_id);

    // Of kind and method opening, into no money account, with no reference, received and entered on the switch-over
    // date, numbered from the opening counter.
    expect([$deposit->kind, $deposit->method, $deposit->deposit_account_id, $deposit->bank_ref, $deposit->bank_ref_key, $deposit->receipt_no, $deposit->received_on->toDateString(), $deposit->entry_date->toDateString(), $deposit->amount->format(), $deposit->student_id])
        ->toBe([DepositKind::Opening, PaymentMethod::Opening, null, null, null, 'OPN-2026-000001', '2026-03-01', '2026-03-01', 'Nu. 12,500.00', $karma->student_id])
        // P25: an opening journal on the switch-over date, 3900 against 2400 for the student.
        ->and(Journal::query()->where('source_type', DepositReceived::SOURCE_TYPE)->where('source_id', $deposit->id)->sole()->only(['kind', 'source_event']))
        ->toBe(['kind' => JournalKind::Opening, 'source_event' => 'recorded'])
        ->and(odLines($deposit))->toBe([
            ['3900', 'Nu. 12,500.00', 'Nu. 0.00', null],
            ['2400', 'Nu. 0.00', 'Nu. 12,500.00', $karma->student_id],
        ])
        ->and(odHeld($karma->student_id))->toBe('Nu. 12,500.00')
        ->and(DepositsHeld::available($karma->student_id)->format())->toBe('Nu. 12,500.00')
        ->and(AuditEvent::query()->where('action', RecordOpeningDeposit::AUDIT)->where('subject_id', $deposit->id)->sole()->after)
        ->toMatchArray(['number' => 'OPN-2026-000001', 'amount' => 1_250_000, 'student_id' => $karma->student_id, 'received_on' => '2026-03-01']);

    // Opening documents share the counter: an opening credit after it takes the next number.
    expect(app(RecordOpeningCredit::class)->handle($sonam->student_id, Money::ngultrum(600))->receipt_no)->toBe('OPN-2026-000002')
        ->and(FeeDocumentChecks::problems())->toBe([])
        // The locks of an opening entry (design 5.5): the student, the enrolment, the fee enrolments, then the month.
        ->and(array_slice(LockOrder::record(fn () => odDeposit($sonam->student_id)), 0, 4))->toBe(['students key share', 'enrolments share', 'fee_enrolments update', 'fiscal_periods share']);
});

it('lets a student have opening arrears and an opening deposit, and refuses a second opening deposit', function (): void {
    ['karma' => $karma, 'sonam' => $sonam] = odSchool();
    app(RecordOpeningArrears::class)->handle($karma->student_id, null, Money::ngultrum(28_000), CarbonImmutable::parse('2026-01-10'), 'Owed for January and February');
    app(RecordOpeningCredit::class)->handle($sonam->student_id, Money::ngultrum(600));

    // Beside arrears or a credit: a deposit is not their one opening balance.
    odDeposit($karma->student_id);
    odDeposit($sonam->student_id, 10_000);

    expect(refusedWith(fn () => odDeposit($karma->student_id, 2_000)))->toBe('student_id|fees.deposit.opening.already_entered')
        // And the arrears' own rule still holds after a deposit.
        ->and(refusedWith(fn () => app(RecordOpeningCredit::class)->handle($karma->student_id, Money::ngultrum(1))))->toBe('student_id|fees.opening.already_entered')
        ->and(refusedWith(fn () => odDeposit($karma->student_id, 0)))->toBe('amount|fees.opening.amount_positive')
        ->and(refusedWith(fn () => odDeposit(Student::factory()->create()->id)))->toBe('student_id|fees.opening.no_enrolment')
        ->and(FeeDeposit::query()->where('kind', DepositKind::Opening)->count())->toBe(2)
        ->and(odHeld($karma->student_id))->toBe('Nu. 12,500.00')
        ->and(odHeld($sonam->student_id))->toBe('Nu. 10,000.00');

    // The unique index is the backstop: a second standing opening deposit cannot be written past the Action.
    $first = FeeDeposit::query()->where('student_id', $karma->student_id)->sole();
    expect(fn () => DB::transaction(fn () => FeeDeposit::query()->create([...$first->only(['student_id', 'kind', 'amount', 'method', 'recorded_by_user_id', 'payload_hash']),
        'received_on' => '2026-03-01', 'entry_date' => '2026-03-01', 'receipt_no' => 'OPN-2026-999999', 'recorded_at' => now()])))
        ->toThrow(QueryException::class, 'fee_deposits_opening_once');
});

it('counts opening deposits in the opening check: 20 students at Nu. 12,500 make Nu. 2,50,000 on 2400, and the difference against a typed Nu. 2,50,000 is nothing', function (): void {
    ['section' => $section] = odSchool();
    $students = odTwenty($section);
    app(SaveOpeningFigures::class)->handle([
        ['account_id' => LedgerChart::account('1100')->id, 'side' => Side::Debit, 'amount' => Money::ngultrum(250_000)],
        ['account_id' => LedgerChart::account('2400')->id, 'side' => Side::Credit, 'amount' => Money::ngultrum(250_000)],
    ]);
    app(PostOpeningJournal::class)->handle();

    // Typed, but nothing per student yet: 2400 is a student control account, so only compared, never posted.
    expect(odCheck2400())->toBe(['-Nu. 250,000.00', 'Nu. 0.00', '-Nu. 250,000.00'])
        ->and(OpeningReads::settled())->toBeFalse();

    foreach ($students as $enrolment) {
        odDeposit($enrolment->student_id);
    }

    expect(odCheck2400())->toBe(['-Nu. 250,000.00', '-Nu. 250,000.00', 'Nu. 0.00'])
        ->and(OpeningReads::openingEquity()->format())->toBe('Nu. 0.00')
        ->and(OpeningReads::settled())->toBeTrue();
});

it('clears the difference a typed 2400 figure left at the conversion (R81): the opening deposits per student settle it, and a void opens it again', function (): void {
    ['section' => $section] = odSchool();
    $students = odTwenty($section);
    // The school as it stood before B2.1's migration: 2400 a plain liability, typed in the opening figures.
    AccountMapping::query()->whereIn('mapping_key', [SecurityDepositsAccount::HELD, SecurityDepositsAccount::KEPT])->get()->each(fn (AccountMapping $mapping) => $mapping->delete());
    LedgerChart::account('4295')->delete();
    LedgerChart::account('2400')->forceFill(['name' => 'Refundable deposits held', 'is_control' => false, 'party_kind' => null])->save();
    app(SaveOpeningFigures::class)->handle([
        ['account_id' => LedgerChart::account('1100')->id, 'side' => Side::Debit, 'amount' => Money::ngultrum(250_000)],
        ['account_id' => LedgerChart::account('2400')->id, 'side' => Side::Credit, 'amount' => Money::ngultrum(250_000)],
    ]);
    // Without the mapping, no opening deposit can be entered yet.
    expect(refusedWith(fn () => odDeposit($students[0]->student_id)))->toBe('form|fees.deposit.not_set_up');

    // Converted, then the opening journal posted: 2400 is left out of it, and the opening is not settled.
    expect(app(SecurityDepositsAccount::class)->convert())->toBeNull();
    app(PostOpeningJournal::class)->handle();
    expect(OpeningReads::settled())->toBeFalse();

    // Each student's deposit entered (the first typed on the screen): the per-student total now agrees with 2400's.
    $screen = Livewire::test(OpeningBalances::class)
        ->set('admissionNo', Student::query()->findOrFail($students[0]->student_id)->admission_no)->set('kind', 'deposit')->set('amount', '12,500')->call('save');
    $screen->assertHasNoErrors();
    foreach (array_slice($students, 1) as $enrolment) {
        odDeposit($enrolment->student_id);
    }
    expect(odCheck2400())->toBe(['-Nu. 250,000.00', '-Nu. 250,000.00', 'Nu. 0.00'])
        ->and(OpeningReads::settled())->toBeTrue();

    // One voided: the difference is back until it is entered again.
    $one = FeeDeposit::query()->where('student_id', $students[3]->student_id)->sole();
    app(VoidDeposit::class)->handle($one, 'Entered for the wrong student');
    expect(OpeningReads::settled())->toBeFalse();
    odDeposit($students[3]->student_id);
    expect(OpeningReads::settled())->toBeTrue();
});

it('refuses once the switch-over month is closed, and without fees.setup.manage', function (): void {
    ['school' => $school, 'karma' => $karma, 'sonam' => $sonam] = odSchool();

    foreach ([Role::Facilitator, Role::Principal] as $role) {
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
        expect(fn () => odDeposit($karma->student_id))->toThrow(AuthorizationException::class);
    }
    ActsInSchool::asSupport($school);
    expect(fn () => odDeposit($karma->student_id))->toThrow(AuthorizationException::class);

    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Accountant));
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole());
    expect(refusedWith(fn () => odDeposit($sonam->student_id)))->toBe('form|fees.opening.locked')
        ->and(FeeDeposit::query()->count())->toBe(0);
});

it('voids an opening deposit, reversing P25, and then takes a new one', function (): void {
    ['karma' => $karma] = odSchool();
    $deposit = odDeposit($karma->student_id);

    // On the screen: the entry, with Void for the accountant the day it was entered; the dialog asks a reason.
    $screen = Livewire::test(OpeningBalances::class)->assertOk()->assertSee('OPN-2026-000001')->assertSee(__('fees.opening.kind.deposit'))->assertSeeHtml('askVoidOf')
        ->call('askVoidOf', $deposit->id)->set('reason', 'Entered for the wrong student')->call('void');
    $screen->assertHasNoErrors();

    expect($deposit->refresh()->voided_at)->not->toBeNull()
        ->and($deposit->void_reason)->toBe('Entered for the wrong student')
        // The reversal of P25, on the switch-over date while its month is open, a reversal of an opening journal.
        ->and(Journal::query()->where('source_type', DepositReceived::SOURCE_TYPE)->where('source_id', $deposit->id)->where('source_event', VoidDeposit::EVENT)->sole()->only(['kind']))
        ->toBe(['kind' => JournalKind::Reversal])
        ->and(odLines($deposit, VoidDeposit::EVENT))->toBe([
            ['3900', 'Nu. 0.00', 'Nu. 12,500.00', null],
            ['2400', 'Nu. 12,500.00', 'Nu. 0.00', $karma->student_id],
        ])
        ->and(odHeld($karma->student_id))->toBe('Nu. 0.00');
    $screen->assertSee(__('fees.opening.voided'));

    // A new one may be entered now, under the next number; the voided number is kept.
    $again = odDeposit($karma->student_id, 15_000);
    expect($again->receipt_no)->toBe('OPN-2026-000002')
        ->and(odHeld($karma->student_id))->toBe('Nu. 15,000.00')
        ->and(FeeDocumentChecks::problems())->toBe([]);

    // A received deposit is not voided from this screen; and the day after, the accountant is offered no Void.
    $received = app(RecordDeposit::class)->handle(new RecordDepositInput((string) Str::uuid7(), $karma->student_id, Money::ngultrum(5_000), CarbonImmutable::parse('2026-03-12'), PaymentMethod::BankTransfer, FeePayments::account(), 'BT-7001'));
    Livewire::test(OpeningBalances::class)->call('askVoidOf', $received->id)->assertForbidden();
    Carbon::setTestNow('2026-11-16 10:00:00');
    Livewire::test(OpeningBalances::class)->assertSee('OPN-2026-000002')->assertDontSeeHtml('askVoidOf')
        ->call('askVoidOf', $again->id)->assertForbidden();
    expect($received->refresh()->voided_at)->toBeNull();
});

/** A student enrolled in $section from March who has left on 1 March 2026 (marked left in People by the school admin). */
function odLeaver(School $school, Section $section): Enrolment
{
    $tashi = Student::factory()->create(['first_name' => 'Tashi', 'last_name' => 'Wangmo']);
    $enrolment = app(EnrolStudent::class)->handle($tashi, $section, CarbonImmutable::parse('2026-03-01'));
    $accountant = auth()->user() ?? throw new LogicException('No one is signed in.');
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::SchoolAdmin));
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-03-01'], $tashi);
    ActsInSchool::signedIn($school, $accountant);

    return $enrolment;
}

it('marks a leaver\'s fee enrolment not billed when a deposit is entered with not billed, and refuses not billed for an active student (R104)', function (): void {
    ['school' => $school, 'section' => $section, 'karma' => $karma] = odSchool();
    $leaver = odLeaver($school, $section);
    $accountant = auth()->user() ?? throw new LogicException('No one is signed in.');

    $deposit = app(RecordOpeningDeposit::class)->handle($leaver->student_id, Money::ngultrum(12_500), null, true);

    $fees = FeeEnrolment::query()->where('enrolment_id', $leaver->id)->sole();
    expect([$fees->period_kind, $fees->confirmed_by_user_id])->toBe([PeriodKind::NotBilled, $accountant->getAuthIdentifier()])
        ->and(AuditEvent::query()->where('action', RecordOpeningDeposit::AUDIT)->where('subject_id', $deposit->id)->sole()->after)->toMatchArray(['not_billed' => true]);

    // An active student is never marked not billed: refused, and nothing written.
    expect(refusedWith(fn () => app(RecordOpeningDeposit::class)->handle($karma->student_id, Money::ngultrum(12_500), null, true)))->toBe('not_billed|fees.opening.not_billed_active')
        ->and(FeeDeposit::query()->where('student_id', $karma->student_id)->count())->toBe(0)
        ->and(FeeEnrolment::query()->where('enrolment_id', $karma->id)->value('period_kind'))->not->toBe(PeriodKind::NotBilled->value);
});

it('offers a security deposit in the Balance choice only while the school has the fees.deposit mapping', function (): void {
    odSchool();

    expect(Livewire::test(OpeningBalances::class)->assertOk()->viewData('kindOptions'))->toHaveKey('deposit');

    AccountMapping::query()->where('mapping_key', SecurityDepositsAccount::HELD)->sole()->delete();
    expect(Livewire::test(OpeningBalances::class)->assertOk()->viewData('kindOptions'))->toBe([
        'arrears' => __('fees.opening.kind.arrears'),
        'credit' => __('fees.opening.kind.credit'),
    ]);
});

it('leaves an opening deposit out of the day sheet: it is no money received (accountant round 2 review, M6)', function (): void {
    ['karma' => $karma] = odSchool();
    $deposit = odDeposit($karma->student_id);
    $day = $deposit->entry_date;

    $names = array_column([...app(ReportRegistry::class)->get(FeeReports::DAILY_COLLECTION)->rows(['day' => $day->toDateString()])], 'name');
    expect(FeeCollections::depositsOn($day)->all())->toBe([])
        ->and($names)->not->toContain(__('fees.reports.daily_collection.deposits'))
        ->and($names)->not->toContain($deposit->receipt_no);
});
