<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\CancelCharge;
use App\Modules\Fees\Actions\ProposeConcession;
use App\Modules\Fees\Actions\RecordOpeningArrears;
use App\Modules\Fees\Actions\RecordOpeningCredit;
use App\Modules\Fees\Actions\RequestWriteOff;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\Calculation\ChargeStatus;
use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\ChargeState;
use App\Modules\Fees\ConcessionMethod;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Livewire\OpeningBalances;
use App\Modules\Fees\Livewire\Payments\Index;
use App\Modules\Fees\Livewire\Payments\Receipt;
use App\Modules\Fees\Livewire\StudentFees;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeConcessionType;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\PeriodKind;
use App\Modules\Fees\Queries\ChargeFactsReader;
use App\Modules\Fees\Queries\FeeCollections;
use App\Modules\Fees\Queries\FeeStatus;
use App\Modules\Fees\Queries\FeeStatusFilter;
use App\Modules\Fees\Queries\FeeStatusRow;
use App\Modules\Fees\Queries\OpeningBalances as OpeningEntries;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\Queries\Statement;
use App\Modules\Fees\Queries\StatementRow;
use App\Modules\Fees\Queries\StudentsInArrears;
use App\Modules\Fees\Queries\StudentStatement;
use App\Modules\Fees\Reports\FeeReports;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Numbering\Numbering;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeCancellations;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\LedgerChart;
use Tests\Support\LockOrder;
use Tests\Support\Periods;

/*
 * Student opening balances (design 3.16, D46, D53; C15): what each student owed, or held in credit, in the old books
 * on the switch-over date. Arrears are a charge (`source = opening`, the opening balance head, issued on the
 * switch-over date, due on its original due date; P2); a credit is a payment (`method = opening`, into no account,
 * numbered OPN-…; P7). Both post against Opening balance equity in an opening journal. fees.setup.manage; locked once
 * the switch-over month is closed; one entry a student.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * FeePayments::school() (switched over on 1 March 2026, the accountant signed in, Pema charged March) with Karma
 * and Sonam enrolled from March, nothing charged.
 *
 * @return array{school: School, section: Section, pema: Enrolment, karma: Enrolment, sonam: Enrolment}
 */
function obSchool(): array
{
    ['school' => $school, 'section' => $section, 'pema' => $pema] = FeePayments::school();

    return ['school' => $school, 'section' => $section, 'pema' => $pema, 'karma' => FeeEnrolments::enrol($section, 'Karma'), 'sonam' => FeeEnrolments::enrol($section, 'Sonam')];
}

function obArrears(string $studentId, int $ngultrum = 28_000, string $due = '2026-01-10', ?string $enrolmentId = null, bool $notBilled = false, string $description = 'Owed for January and February 2026'): FeeCharge
{
    return app(RecordOpeningArrears::class)->handle($studentId, $enrolmentId, Money::ngultrum($ngultrum), CarbonImmutable::parse($due), $description, $notBilled);
}

function obCredit(string $studentId, int $ngultrum = 6_000): FeePayment
{
    return app(RecordOpeningCredit::class)->handle($studentId, Money::ngultrum($ngultrum));
}

/**
 * The lines of the journal posted for a source key, as [account code, debit, credit, party].
 *
 * @return list<array{string, string, string, string|null}>
 */
function obLines(string $sourceType, string $sourceId, string $event): array
{
    $journal = app(SourceJournals::class)->journal($sourceType, $sourceId, $event) ?? throw new LogicException("No journal for {$sourceType} {$sourceId} {$event}.");
    $codes = array_flip(array_map(fn ($account): string => $account->id, LedgerChart::byCode()));

    return array_values(JournalLine::query()->where('journal_id', $journal->id)->orderBy('line_no')->get()
        ->map(fn (JournalLine $line): array => [(string) $codes[$line->account_id], $line->debit_amount->format(), $line->credit_amount->format(), $line->party_id])->all());
}

/**
 * A report's rows for $params, as the export reads them.
 *
 * @param  array<string, mixed>  $params
 * @return list<array<string, mixed>>
 */
function obReport(string $key, array $params = []): array
{
    return array_values([...app(ReportRegistry::class)->get($key)->rows($params)]);
}

/**
 * The row of $rows named $name.
 *
 * @param  list<array<string, mixed>>  $rows
 * @return array<string, mixed>
 */
function obRow(array $rows, string $name): array
{
    foreach ($rows as $row) {
        if (($row['name'] ?? null) === $name) {
            return $row;
        }
    }

    throw new LogicException("No row named [{$name}].");
}

function obCell(mixed $value): string
{
    return $value instanceof Money ? $value->format() : (is_scalar($value) ? (string) $value : '');
}

/**
 * The statement's rows as [day, kind, debit, credit, balance].
 *
 * @return list<array{string, string, string, string, string}>
 */
function obStatement(Statement $statement): array
{
    return array_map(fn (StatementRow $row): array => [$row->on->toDateString(), $row->kind, $row->debit->format(), $row->credit->format(), $row->balance->format()], $statement->rows);
}

function obBalance(string $mapping, string $studentId): string
{
    return app(PartyBalances::class)->balance($mapping, PartyKind::Student, $studentId)->format();
}

it('opening arrears post to opening equity', function (): void {
    ['karma' => $karma] = obSchool();

    $charge = obArrears($karma->student_id, description: '  Owed for January and February 2026 ');

    $head = FeeHead::query()->where('system_key', FeeHead::OPENING_BALANCE)->sole();
    // On the student's enrolment, under the opening balance head, issued on the switch-over date and due on its own
    // day in the old books (so it ages and is overdue from then), covering no months.
    expect([$charge->source, $charge->basis, $charge->fee_head_id, $charge->enrolment_id, $charge->amount->format(), $charge->issued_on->toDateString(), $charge->due_on->toDateString(), $charge->description])
        ->toBe([ChargeSource::Opening, FeeBasis::AdHoc, $head->id, $karma->id, 'Nu. 28,000.00', '2026-03-01', '2026-01-10', 'Owed for January and February 2026'])
        ->and([$charge->covers_from, $charge->covers_to, $charge->months])->toBe([null, null, null])
        ->and(Outstanding::of([$charge])[$charge->id]->format())->toBe('Nu. 28,000.00')
        ->and(ChargeStatus::of(ChargeFactsReader::facts($charge), CarbonImmutable::parse('2026-11-15'), 0))->toBe(ChargeState::Overdue);

    // P2: an opening journal on the switch-over date, receivable against 3900 Opening balance equity; no income.
    $journal = Journal::query()->where('source_type', 'fees.charge')->where('source_id', $charge->id)->sole();
    expect([$journal->kind, $journal->entry_date->toDateString(), $journal->source_event])->toBe([JournalKind::Opening, '2026-03-01', 'issued'])
        ->and(obLines('fees.charge', $charge->id, 'issued'))->toBe([
            ['1200', 'Nu. 28,000.00', 'Nu. 0.00', $karma->student_id],
            ['3900', 'Nu. 0.00', 'Nu. 28,000.00', null],
        ])
        ->and(obBalance('fees.receivable', $karma->student_id))->toBe('Nu. 28,000.00')
        ->and(FeeCancellations::net($head->income_account_id))->toBe('Nu. 0.00')
        ->and(AuditEvent::query()->where('action', RecordOpeningArrears::AUDIT)->where('subject_id', $charge->id)->sole()->after)
        ->toMatchArray(['amount' => 2_800_000, 'due_on' => '2026-01-10', 'not_billed' => false]);
});

it('opening credit becomes advance', function (): void {
    ['sonam' => $sonam] = obSchool();

    $credit = obCredit($sonam->student_id);

    // A payment of method opening, into no account, with no reference, on the switch-over date, numbered by its own
    // counter (OPN-…), its one line the student's.
    expect([$credit->method, $credit->deposit_account_id, $credit->bank_ref, $credit->receipt_no, $credit->received_on->toDateString(), $credit->entry_date->toDateString(), $credit->amount->format()])
        ->toBe([PaymentMethod::Opening, null, null, 'OPN-2026-000001', '2026-03-01', '2026-03-01', 'Nu. 6,000.00'])
        ->and($credit->lines()->sole()->only(['student_id']))->toBe(['student_id' => $sonam->student_id])
        // P7: opening equity against the student's advance, an opening journal; all of it held in advance.
        ->and(Journal::query()->where('source_type', 'fees.payment')->where('source_id', $credit->id)->sole()->kind)->toBe(JournalKind::Opening)
        ->and(obLines('fees.payment', $credit->id, 'recorded'))->toBe([
            ['3900', 'Nu. 6,000.00', 'Nu. 0.00', null],
            ['2100', 'Nu. 0.00', 'Nu. 6,000.00', $sonam->student_id],
        ])
        ->and(obBalance('fees.advance', $sonam->student_id))->toBe('Nu. 6,000.00')
        ->and(Outstanding::advancePerStudent()[$sonam->student_id]->format())->toBe('Nu. 6,000.00')
        ->and(AuditEvent::query()->where('action', RecordOpeningCredit::AUDIT)->where('subject_id', $credit->id)->sole()->after)
        ->toMatchArray(['number' => 'OPN-2026-000001', 'amount' => 600_000]);
});

it('is locked once the first month is closed', function (): void {
    ['karma' => $karma, 'sonam' => $sonam] = obSchool();
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole());

    expect(refusedWith(fn () => obArrears($karma->student_id)))->toBe('form|fees.opening.locked')
        ->and(refusedWith(fn () => obCredit($sonam->student_id)))->toBe('form|fees.opening.locked')
        ->and(FeeCharge::query()->where('source', ChargeSource::Opening)->count())->toBe(0)
        ->and(FeePayment::query()->where('method', PaymentMethod::Opening)->count())->toBe(0);

    // The screen says so, and offers neither the form nor the import.
    Livewire::test(OpeningBalances::class)->assertOk()->assertSee(__('fees.opening.locked'))
        ->assertDontSee(__('fees.opening.save'))->assertDontSee(__('fees.opening.import.upload'))
        ->set('admissionNo', Student::query()->findOrFail($karma->student_id)->admission_no)->set('amount', '100')->set('originalDueOn', '2026-01-10')
        ->call('save')->assertHasErrors(['formError']);
});

it('an opening credit is not a receipt in the receipt register', function (): void {
    ['pema' => $pema, 'sonam' => $sonam] = obSchool();
    FeePayments::record([[$pema->student_id, 14_000]]);
    obCredit($sonam->student_id);

    // Numbered by its own counter: the receipt counter handed out one number, the register lists one receipt, none
    // missing, none unread (an OPN number in the register would make the year unprovable).
    $rows = obReport(FeeReports::RECEIPT_REGISTER, ['year' => '2026']);
    expect(app(Numbering::class)->issued('receipt', '2026'))->toBe(1)
        ->and(app(Numbering::class)->issued('opening', '2026'))->toBe(1)
        ->and(array_column(array_values(array_filter($rows, fn (array $row): bool => isset($row['status']))), 'name'))->toBe(['RCT-2026-000001'])
        ->and(obRow($rows, __('fees.reports.register.missing'))['sequence'])->toBe(0)
        ->and(obRow($rows, __('fees.reports.register.unread'))['sequence'])->toBe(0)
        // Nor a collection: nothing came into a money account on the switch-over date.
        ->and(FeeCollections::received()->where('method', PaymentMethod::Opening)->count())->toBe(0);
    $collections = array_column(obReport(FeeReports::COLLECTIONS, ['from' => '2026-03-01', 'to' => '2026-03-31', 'by' => 'method']), 'name');
    $daySheet = array_column(obReport(FeeReports::DAILY_COLLECTION, ['day' => '2026-03-01']), 'name');
    expect(in_array(__('fees.payment.method.mbob'), $collections, true))->toBeTrue()
        ->and(in_array(__('fees.payment.method.opening'), $collections, true))->toBeFalse()
        ->and(in_array('OPN-2026-000001', $daySheet, true))->toBeFalse()
        ->and(in_array(__('fees.payment.method.opening'), $daySheet, true))->toBeFalse();
});

it('refuses opening arrears for a student with no enrolment, and says to add a closed enrolment', function (): void {
    obSchool();
    $left = Student::factory()->create(['first_name' => 'Tashi', 'last_name' => 'Wangmo']);

    $refused = null;
    try {
        obArrears($left->id);
    } catch (FieldError $e) {
        $refused = $e;
    }
    // The message says what to do in People: enrol them in the current year, then mark them left.
    expect($refused?->field.'|'.$refused?->messageKey)->toBe('student_id|fees.opening.no_enrolment')
        ->and(str_contains((string) $refused?->message(), 'People'))->toBeTrue()
        ->and(str_contains((string) $refused?->message(), 'mark them left'))->toBeTrue();
    expect(refusedWith(fn () => obCredit($left->id)))->toBe('student_id|fees.opening.no_enrolment')
        ->and(FeeCharge::query()->where('student_id', $left->id)->count())->toBe(0);
});

it('records opening arrears on a leaver\'s closed enrolment marked not billed, and generation charges that leaver nothing', function (): void {
    ['school' => $school, 'section' => $section] = obSchool();
    // In People: the leaver added, enrolled in the current year, then marked left (O7 closes the enrolment).
    $tashi = Student::factory()->create(['first_name' => 'Tashi', 'last_name' => 'Wangmo']);
    $enrolment = app(EnrolStudent::class)->handle($tashi, $section, CarbonImmutable::parse('2026-03-01'));
    $accountant = auth()->user() ?? throw new LogicException('No one is signed in.');
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::SchoolAdmin));
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-03-01'], $tashi);
    ActsInSchool::signedIn($school, $accountant);

    $charge = obArrears($tashi->id, 9_000, '2025-12-10', notBilled: true);

    $fees = FeeEnrolment::query()->where('enrolment_id', $enrolment->id)->sole();
    expect($charge->enrolment_id)->toBe($enrolment->id)
        ->and($fees->period_kind)->toBe(PeriodKind::NotBilled)
        ->and($fees->confirmed_by_user_id)->toBe($accountant->getAuthIdentifier());

    // Generation, as of every month to come, charges that leaver nothing: only the opening charge stands.
    FeeDues::generate($enrolment, '2026-11-01');
    expect(FeeCharge::query()->where('student_id', $tashi->id)->get()->map(fn (FeeCharge $c): string => $c->source->value)->all())->toBe(['opening'])
        ->and(obBalance('fees.receivable', $tashi->id))->toBe('Nu. 9,000.00');
});

it('refuses not billed for an active enrolment', function (): void {
    ['karma' => $karma] = obSchool();

    expect(refusedWith(fn () => obArrears($karma->student_id, notBilled: true)))->toBe('not_billed|fees.opening.not_billed_active')
        ->and(FeeCharge::query()->where('source', ChargeSource::Opening)->count())->toBe(0)
        ->and(FeeEnrolment::query()->where('enrolment_id', $karma->id)->value('period_kind'))->not->toBe(PeriodKind::NotBilled->value);
});

it('takes one opening entry a student, arrears or a credit', function (): void {
    ['karma' => $karma, 'sonam' => $sonam] = obSchool();
    obArrears($karma->student_id);
    obCredit($sonam->student_id);

    expect(refusedWith(fn () => obArrears($karma->student_id, 1_000)))->toBe('student_id|fees.opening.already_entered')
        ->and(refusedWith(fn () => obCredit($karma->student_id)))->toBe('student_id|fees.opening.already_entered')
        ->and(refusedWith(fn () => obArrears($sonam->student_id)))->toBe('student_id|fees.opening.already_entered')
        ->and(refusedWith(fn () => obCredit($sonam->student_id)))->toBe('student_id|fees.opening.already_entered')
        ->and(FeeCharge::query()->where('source', ChargeSource::Opening)->count())->toBe(1)
        ->and(FeePayment::query()->where('method', PaymentMethod::Opening)->count())->toBe(1);
});

it('refuses an amount of nothing, an unknown student and an enrolment of another student', function (): void {
    ['karma' => $karma, 'sonam' => $sonam] = obSchool();

    expect(refusedWith(fn () => obArrears($karma->student_id, 0)))->toBe('amount|fees.opening.amount_positive')
        ->and(refusedWith(fn () => obCredit($karma->student_id, 0)))->toBe('amount|fees.opening.amount_positive')
        ->and(refusedWith(fn () => obArrears($karma->student_id, description: '  ')))->toBe('description|fees.opening.description_required')
        ->and(refusedWith(fn () => obArrears('not-a-uuid')))->toBe('student_id|fees.opening.student_unknown')
        ->and(refusedWith(fn () => obCredit((string) Str::uuid7())))->toBe('student_id|fees.opening.student_unknown')
        ->and(refusedWith(fn () => obArrears($karma->student_id, enrolmentId: $sonam->id)))->toBe('enrolment_id|fees.opening.enrolment_unknown')
        ->and(FeeCharge::query()->where('source', ChargeSource::Opening)->count())->toBe(0);
});

it('needs fees.setup.manage: a facilitator and support are refused', function (): void {
    ['school' => $school, 'karma' => $karma] = obSchool();

    foreach ([Role::Facilitator, Role::Principal] as $role) {
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
        expect(fn () => obArrears($karma->student_id))->toThrow(AuthorizationException::class)
            ->and(fn () => obCredit($karma->student_id))->toThrow(AuthorizationException::class);
        Livewire::test(OpeningBalances::class)->assertForbidden();
    }
    ActsInSchool::asSupport($school);
    expect(fn () => obArrears($karma->student_id))->toThrow(AuthorizationException::class);
    Livewire::test(OpeningBalances::class)->assertForbidden();

    expect(FeeCharge::query()->where('source', ChargeSource::Opening)->count())->toBe(0);
});

it('takes a charge writer\'s locks in the plan\'s order', function (): void {
    ['karma' => $karma, 'sonam' => $sonam] = obSchool();

    // Design 5.5: the student, the enrolment (read FOR SHARE before a fee enrolment is made), the fee enrolments,
    // then the switch-over month.
    expect(array_slice(LockOrder::record(fn () => obArrears($karma->student_id)), 0, 4))->toBe(['students key share', 'enrolments share', 'fee_enrolments update', 'fiscal_periods share'])
        ->and(array_slice(LockOrder::record(fn () => obCredit($sonam->student_id)), 0, 4))->toBe(['students key share', 'enrolments share', 'fee_enrolments update', 'fiscal_periods share']);
});

it('cancels an opening charge against opening equity, and fee income leaves it out with its cancellation and write-off (ruling C14 M2)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    $karma = FeeEnrolments::enrol(Section::query()->firstOrFail(), 'Karma');
    FeeDues::generate($pema, '2026-11-01');
    $owed = obArrears($pema->student_id, 20_000);
    $other = obArrears($karma->student_id, 8_000);
    $head = FeeHead::query()->where('system_key', FeeHead::OPENING_BALANCE)->sole();

    // Part of Pema's opening charge cancelled (issued in March, so the principal decides), and Nu. 3,000 of Karma's
    // written off.
    $request = app(CancelCharge::class)->handle($owed, Money::ngultrum(5_000), null, 'Paid in the old books after all');
    if (! $request instanceof FeeAdjustmentRequest) {
        throw new LogicException('The cancellation was not asked of the principal.');
    }
    FeeCancellations::approve($school, $request, $principal, $accountant);
    $writeOff = app(RequestWriteOff::class)->handle($other, Money::ngultrum(3_000), 'The family has left the country');
    FeeCancellations::approve($school, $writeOff, $principal, $accountant);

    // The cancellation corrects opening equity (3900), not the head's income account; the write-off is a bad debt.
    $cancellation = FeeChargeAdjustment::query()->where('fee_charge_id', $owed->id)->sole();
    expect(obLines('fees.adjustment', $cancellation->id, 'applied'))->toBe([
        ['3900', 'Nu. 5,000.00', 'Nu. 0.00', null],
        ['1200', 'Nu. 0.00', 'Nu. 5,000.00', $pema->student_id],
    ])
        ->and(obLines('fees.adjustment', FeeChargeAdjustment::query()->where('fee_charge_id', $other->id)->sole()->id, 'applied')[0][0])->toBe('5500')
        ->and(FeeCancellations::net($head->income_account_id))->toBe('Nu. 0.00')
        ->and(obBalance('fees.receivable', $pema->student_id))->toBe(Money::ngultrum(14_000 * 9 + 15_000)->format());

    // Fee income: no row of the opening head (neither the charges nor the cancellation), tuition as charged, and the
    // tie to the books to the chhetrum.
    $rows = obReport(FeeReports::INCOME, ['from' => '2026-01-01', 'to' => '2026-11-30']);
    expect(array_column($rows, 'name'))->not->toContain($head->name)
        ->and(obCell(obRow($rows, FeeDues::head('TUI')->name)['charged']))->toBe(Money::ngultrum(14_000 * 9)->format())
        ->and(obCell(obRow($rows, __('fees.reports.income.total_by_head'))['cancelled']))->toBe('Nu. 0.00')
        ->and(obCell(obRow($rows, __('fees.reports.income.differences'))['difference']))->toBe('Nu. 0.00');
});

it('applies no concession to an opening charge', function (): void {
    ['karma' => $karma] = obSchool();
    obArrears($karma->student_id);

    expect(refusedWith(fn () => app(ProposeConcession::class)->handle($karma, FeeConcessionType::query()->where('name', 'Scholarship')->sole(),
        FeeHead::query()->where('system_key', FeeHead::OPENING_BALANCE)->sole(), ConcessionMethod::Percent, '0.5', null, CarbonImmutable::parse('2026-03-01'), null, 'Half off')))
        ->toBe('fee_head_id|fees.concession.head_not_generated');
});

it('reminds no one of opening arrears unless the school ticked it at switch-on (D53)', function (): void {
    ['karma' => $karma] = obSchool();
    obArrears($karma->student_id);
    $today = CarbonImmutable::parse('2026-11-15');

    expect(array_keys(StudentsInArrears::on($today, [$karma->student_id])))->toBe([]);

    app(SaveSetting::class)->handle('fees.opening_arrears_reminders', true);
    expect(StudentsInArrears::on($today, [$karma->student_id])[$karma->student_id]['amount']->format())->toBe('Nu. 28,000.00');
});

it('shows opening arrears and credit on the statement and fee status, dated the switch-over day, tied to the books', function (): void {
    ['karma' => $karma, 'sonam' => $sonam, 'section' => $section] = obSchool();
    obArrears($karma->student_id);
    obCredit($sonam->student_id);

    $karmaStatement = StudentStatement::for(Student::query()->findOrFail($karma->student_id), null, null);
    $sonamStatement = StudentStatement::for(Student::query()->findOrFail($sonam->student_id), null, null);
    expect(obStatement($karmaStatement))->toBe([['2026-03-01', 'charge', 'Nu. 28,000.00', 'Nu. 0.00', 'Nu. 28,000.00']])
        ->and($karmaStatement->difference->isZero())->toBeTrue()
        ->and(obStatement($sonamStatement))->toBe([['2026-03-01', 'payment', 'Nu. 0.00', 'Nu. 6,000.00', '-Nu. 6,000.00']])
        ->and($sonamStatement->difference->isZero())->toBeTrue()
        // Before the switch-over day there was nothing in these books.
        ->and(StudentStatement::for(Student::query()->findOrFail($karma->student_id), null, CarbonImmutable::parse('2026-02-28'))->closing->format())->toBe('Nu. 0.00');

    // Fee status: Karma owes it, overdue since its original due day; Sonam holds the credit as advance.
    $rows = collect(FeeStatus::table(new FeeStatusFilter($section->academic_year_id, sectionId: $section->id))->rows)->keyBy(fn (FeeStatusRow $row): string => $row->id);
    $karmaRow = $rows[$karma->student_id] ?? throw new LogicException('Karma is not listed.');
    $sonamRow = $rows[$sonam->student_id] ?? throw new LogicException('Sonam is not listed.');
    expect([$karmaRow->outstanding->format(), $karmaRow->overdue->format()])->toBe(['Nu. 28,000.00', 'Nu. 28,000.00'])
        ->and($sonamRow->advance->format())->toBe('Nu. 6,000.00');
});

it('enters one balance at a time on the screen', function (): void {
    ['karma' => $karma, 'sonam' => $sonam] = obSchool();
    $admission = fn (Enrolment $e): string => Student::query()->findOrFail($e->student_id)->admission_no;

    $page = Livewire::test(OpeningBalances::class)->assertOk()
        ->set('admissionNo', $admission($karma))->set('kind', 'arrears')->set('amount', '28,000.50')->set('originalDueOn', '2026-01-10')->set('description', 'Owed for January')
        ->call('save');
    $page->assertHasNoErrors();
    $page->set('admissionNo', $admission($sonam))->set('kind', 'credit')->set('amount', '6000')->call('save');
    $page->assertHasNoErrors();
    $page->assertSee('Nu. 28,000.50')->assertSee('OPN-2026-000001');
    // An unknown admission number, and a second entry, are refused on their fields.
    $page->set('admissionNo', 'NO-SUCH')->set('kind', 'credit')->set('amount', '10')->call('save');
    $page->assertHasErrors(['admissionNo']);
    $page->set('admissionNo', $admission($karma))->call('save');
    $page->assertHasErrors(['admissionNo']);

    expect(FeeCharge::query()->where('source', ChargeSource::Opening)->sole()->amount->format())->toBe('Nu. 28,000.50')
        ->and(FeePayment::query()->where('method', PaymentMethod::Opening)->sole()->amount->format())->toBe('Nu. 6,000.00');
});

it('reaches an opening credit\'s page from the payments list and the opening balances, offers Void there, and shows nothing that looks like a receipt (review M3, re-review R1)', function (): void {
    ['school' => $school, 'sonam' => $sonam] = obSchool();
    $credit = obCredit($sonam->student_id);
    $page = route('fees.payments.receipt', ['school' => $school, 'payment' => $credit->id]);

    // Linked from the payments list and from the opening balances' entries; on the student page with its number.
    $list = Livewire::test(Index::class)->assertOk()->assertSee('OPN-2026-000001');
    expect($list->html())->toContain($page)
        ->and(Livewire::test(OpeningBalances::class)->assertOk()->html())->toContain($page);
    Livewire::test(StudentFees::class, ['student' => Student::query()->findOrFail($sonam->student_id)])->assertOk()->assertSee('OPN-2026-000001');

    // Its page says what it is and offers Void (the accountant, the day it was entered), with no receipt frame, no
    // print and no reprint; a reprint is refused.
    $receipt = Livewire::test(Receipt::class, ['payment' => $credit])->assertOk()
        ->assertSee(__('fees.opening.credit_page_title', ['number' => 'OPN-2026-000001']))
        ->assertSee(__('fees.opening.credit_not_a_receipt'))->assertDontSee(__('fees.payments.receipt.open_tab'))
        ->assertSee(__('fees.payments.receipt.void'))
        ->assertDontSee(__('fees.payments.receipt.reprint'))
        ->assertDontSee(__('fees.payments.receipt.print'));
    expect($receipt->html())->not->toContain('<iframe');
    $receipt->call('reprint');
    $receipt->assertHasErrors(['formError']);

    // And the print route refuses it.
    http()->get(route('fees.payments.print', ['school' => $school, 'payment' => $credit->id]))->assertNotFound();
});

it('marks an opening charge cancelled in full in the entries, as a voided credit is (re-review R3)', function (): void {
    ['karma' => $karma] = obSchool();
    Carbon::setTestNow('2026-03-15 10:00:00');
    $wrong = obArrears($karma->student_id, 2_000);
    app(CancelCharge::class)->handle($wrong, null, null, 'Typed wrongly');
    obArrears($karma->student_id, 20_000);

    $entries = OpeningEntries::entries(OpeningBalances::SHOWN);
    expect(array_map(fn (array $entry): array => [$entry['amount']->format(), $entry['cancelled']], $entries))->toBe([['Nu. 20,000.00', false], ['Nu. 2,000.00', true]]);
    Livewire::test(OpeningBalances::class)->assertSee(__('fees.opening.cancelled'));
});

it('voids an opening credit as any payment, its opening journal reversed, and the student may be entered again', function (): void {
    ['school' => $school, 'sonam' => $sonam] = obSchool();
    $accountant = auth()->user() ?? throw new LogicException('No one is signed in.');
    $credit = obCredit($sonam->student_id);

    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    app(VoidPayment::class)->handle($credit, 'Entered for the wrong student');
    ActsInSchool::signedIn($school, $accountant);

    $reversal = Journal::query()->where('source_type', 'fees.payment')->where('source_id', $credit->id)->where('source_event', 'voided')->sole();
    expect($reversal->kind)->toBe(JournalKind::Reversal)
        ->and($reversal->entry_date->toDateString())->toBe('2026-03-01')
        ->and(obBalance('fees.advance', $sonam->student_id))->toBe('Nu. 0.00')
        ->and(obCredit($sonam->student_id, 4_000)->receipt_no)->toBe('OPN-2026-000002')
        ->and(obBalance('fees.advance', $sonam->student_id))->toBe('Nu. 4,000.00');
});

it('enters arrears again once the wrong opening charge is cancelled in full, and still refuses one part cancelled (review I1)', function (): void {
    ['karma' => $karma, 'sonam' => $sonam] = obSchool();
    Carbon::setTestNow('2026-03-15 10:00:00');
    // Nu. 2,000 typed instead of Nu. 20,000, in the open switch-over month: cancelled in full at once (unpaid, its
    // issue month), then the right amount entered.
    $wrong = obArrears($karma->student_id, 2_000);
    app(CancelCharge::class)->handle($wrong, null, null, 'Typed wrongly');
    $right = obArrears($karma->student_id, 20_000);

    expect($right->amount->format())->toBe('Nu. 20,000.00')
        ->and(FeeCharge::query()->where('student_id', $karma->student_id)->where('source', ChargeSource::Opening)->count())->toBe(2)
        ->and(obBalance('fees.receivable', $karma->student_id))->toBe('Nu. 20,000.00');

    // Part cancelled, it still stands as the student's entry.
    $part = obArrears($sonam->student_id, 9_000);
    app(CancelCharge::class)->handle($part, Money::ngultrum(1_000), null, 'Paid in part in the old books');
    expect(refusedWith(fn () => obArrears($sonam->student_id, 8_000)))->toBe('student_id|fees.opening.already_entered')
        ->and(refusedWith(fn () => obCredit($sonam->student_id)))->toBe('student_id|fees.opening.already_entered');
});

it('refuses an original due date before 2000 or after the switch-over date (review M8)', function (): void {
    ['karma' => $karma] = obSchool();

    expect(refusedWith(fn () => obArrears($karma->student_id, due: '1999-12-31')))->toBe('original_due_on|fees.opening.due_on_out_of_range')
        ->and(refusedWith(fn () => obArrears($karma->student_id, due: '0026-02-10')))->toBe('original_due_on|fees.opening.due_on_out_of_range')
        ->and(refusedWith(fn () => obArrears($karma->student_id, due: '2026-03-02')))->toBe('original_due_on|fees.opening.due_on_out_of_range')
        ->and(FeeCharge::query()->where('source', ChargeSource::Opening)->count())->toBe(0)
        // The bounds themselves are taken.
        ->and(obArrears($karma->student_id, due: '2026-03-01')->due_on->toDateString())->toBe('2026-03-01');
});

it('refuses an impossible date on the screen under its field (review M2)', function (): void {
    ['karma' => $karma] = obSchool();
    $page = Livewire::test(OpeningBalances::class)->set('admissionNo', Student::query()->findOrFail($karma->student_id)->admission_no)->set('kind', 'arrears')->set('amount', '100');

    foreach (['2026-02-31', '2026-13-01', '10 Feb'] as $typed) {
        $page->set('originalDueOn', $typed)->call('save');
        $page->assertHasErrors(['originalDueOn']);
    }
    expect(FeeCharge::query()->where('source', ChargeSource::Opening)->count())->toBe(0);
});
