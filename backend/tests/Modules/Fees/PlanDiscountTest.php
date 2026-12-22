<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ApplyAdvance;
use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\ChargeStatus;
use App\Modules\Fees\ChargeState;
use App\Modules\Fees\Livewire\Payments\Record;
use App\Modules\Fees\Livewire\StudentFees;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\Posting\PlanDiscountGiven;
use App\Modules\Fees\Queries\ChargeFactsReader;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\Queries\PlanDiscountOffers;
use App\Modules\Fees\Queries\StudentStatement;
use App\Modules\Fees\Reports\FeeReports;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\LockOrder;

/*
 * A plan discount earned by paying in time (pilot plan F2.2; spec 6.1; R28, R32, R33, R48; Review Focus 4). The
 * pilot's prices: tuition Nu. 12,500 a month, the annual plan 5% off if paid within 30 days, so the year's charge
 * issued on 1 March is Nu. 1,50,000 with Nu. 7,500 to earn by 31 March: the net price is Nu. 1,42,500.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * FeeDues' school (switched over on $switchOver) with the pilot's schedule from March 2026 and annual the default plan,
 * and Pema enrolled from March (her charge not yet made).
 *
 * @return array{school: School, accountant: User, section: Section, pema: Enrolment}
 */
function pdSchool(string $switchOver = '2026-03-01'): array
{
    $fixture = FeeDues::school(switchOver: $switchOver, publish: false);
    $draft = FeeScheduleVersion::query()->where('academic_year_id', $fixture['year']->id)->with('terms')->sole();
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'),
        [['head_id' => FeeDues::head('TUI')->id, 'class_id' => null, 'amount' => Money::ngultrum(12_500)]],
        [...$draft->rates(), 'annual' => '0.05'], ['annual' => 30]);
    app(SaveSetting::class)->handle('fees.default_plan', 'annual');

    return [...$fixture, 'pema' => FeeEnrolments::enrol($fixture['section'])];
}

function pdCharge(Enrolment $enrolment): FeeCharge
{
    return FeeCharge::query()->where('enrolment_id', $enrolment->id)->where('fee_head_id', FeeDues::head('TUI')->id)->sole();
}

/**
 * The plan discounts written on $charge as [amount, effective on, by], reversals too.
 *
 * @return list<array{string, string, string}>
 */
function pdDiscounts(FeeCharge $charge): array
{
    return array_values(FeeChargeAdjustment::query()->where('fee_charge_id', $charge->id)->where('kind', AdjustmentKind::PlanDiscount)->orderBy('id')->get()
        ->map(fn (FeeChargeAdjustment $a): array => [$a->amount->format(), $a->effective_on->toDateString(), $a->by_user_id])->all());
}

/**
 * What of each payment line of $studentId is on $charge, by the line's payment's received day, in force.
 *
 * @return array<string, string>
 */
function pdPlaced(FeeCharge $charge): array
{
    $placed = [];
    foreach (Outstanding::allocationsInForce()->where('fee_allocations.fee_charge_id', $charge->id)->with('line.payment')->orderBy('fee_allocations.id')->get() as $allocation) {
        $placed[$allocation->line->payment->received_on->toDateString()] = $allocation->amount->format();
    }

    return $placed;
}

/** What $enrolment's student holds in advance. */
function pdAdvance(Enrolment $enrolment): string
{
    return (Outstanding::advancePerStudent()[$enrolment->student_id] ?? Money::zero())->format();
}

/** Every charge of the school stays within its amount: its adjustments and allocations in force never pass it. */
function pdWithin(): void
{
    foreach (FeeCharge::query()->get() as $charge) {
        $adjusted = Money::sum(Outstanding::inForce()->where('fee_charge_adjustments.fee_charge_id', $charge->id)->get()->map(fn (FeeChargeAdjustment $a): Money => $a->amount)->all());
        $allocated = Money::sum(Outstanding::allocationsInForce()->where('fee_allocations.fee_charge_id', $charge->id)->get()->map(fn (FeeAllocation $a): Money => $a->amount)->all());
        expect($adjusted->plus($allocated)->compare($charge->amount))->toBeLessThanOrEqual(0, "{$charge->description} is settled beyond its amount.");
    }
}

/**
 * A payment of $ngultrum for $enrolment's student received on $on, its own journal number, with the clerk's $split.
 *
 * @param  list<array{chargeId: string, amount: Money}>|null  $split
 */
function pdPay(Enrolment $enrolment, int $ngultrum, string $on, ?array $split = null): FeePayment
{
    return FeePayments::record([new PaymentLineInput($enrolment->student_id, Money::ngultrum($ngultrum), $split)], on: $on, ref: 'MB-PD-'.strtoupper(substr(str_replace('-', '', (string) Str::uuid7()), -12)));
}

it('gives Nu. 7,500 when Nu. 1,42,500 is received on 31 March: Fee concessions and scholarships debited, Fees receivable credited for the student, and the charge is settled', function (): void {
    ['pema' => $pema, 'accountant' => $accountant] = pdSchool();
    FeeDues::generate($pema, '2026-03-01');
    $charge = pdCharge($pema);

    pdPay($pema, 142_500, '2026-03-31');

    expect(pdDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-03-31', $accountant->id]])
        ->and(Outstanding::ofCharge($charge)->format())->toBe('Nu. 0.00');

    $adjustment = FeeChargeAdjustment::query()->where('kind', AdjustmentKind::PlanDiscount)->sole();
    $journal = app(SourceJournals::class)->journal(PlanDiscountGiven::SOURCE_TYPE, $adjustment->id, PlanDiscountGiven::EVENT);
    $lines = JournalLine::query()->where('journal_id', $journal?->id)->orderBy('line_no')->get()
        ->map(fn (JournalLine $line): array => [$line->account_id, $line->debit_amount->format(), $line->credit_amount->format(), $line->party_id])->all();
    expect($lines)->toBe([
        [FeeDues::head('TUI')->concession_account_id, 'Nu. 7,500.00', 'Nu. 0.00', null],
        [app(ChartAccounts::class)->idForMapping('fees.receivable'), 'Nu. 0.00', 'Nu. 7,500.00', $pema->student_id],
    ])
        ->and($journal?->entryDate->toDateString())->toBe('2026-03-31')
        // Its audit event, with nobody approving it (R48).
        ->and(AuditEvent::query()->where('action', 'fees.discount.given')->count())->toBe(1);
    pdWithin();
});

it('holds the extra in advance when the parent pays the full Nu. 1,50,000 in March: Nu. 1,42,500 on the charge, Nu. 7,500 in advance, the discount given', function (): void {
    ['pema' => $pema] = pdSchool();
    FeeDues::generate($pema, '2026-03-01');
    $charge = pdCharge($pema);

    pdPay($pema, 150_000, '2026-03-20');

    expect(pdPlaced($charge))->toBe(['2026-03-20' => 'Nu. 142,500.00'])
        ->and(pdAdvance($pema))->toBe('Nu. 7,500.00')
        ->and(array_column(pdDiscounts($charge), 0))->toBe(['Nu. 7,500.00'])
        ->and(Outstanding::ofCharge($charge)->format())->toBe('Nu. 0.00');
    pdWithin();
});

it('gives nothing for Nu. 1,42,500 received on 1 April: Nu. 7,500 stays owed, and nothing happens by itself afterwards', function (): void {
    ['pema' => $pema] = pdSchool();
    FeeDues::generate($pema, '2026-03-01');
    $charge = pdCharge($pema);

    pdPay($pema, 142_500, '2026-04-01');
    // Later runs change nothing: dues again, advance applied.
    FeeDues::generate($pema, '2026-11-15');
    app(ApplyAdvance::class)->handle($pema->student_id, CarbonImmutable::parse('2026-11-15'));

    expect(pdDiscounts($charge))->toBe([])
        ->and(Outstanding::ofCharge($charge)->format())->toBe('Nu. 7,500.00');
    pdWithin();
});

it('counts the Nu. 12,500 received in November and applied on 1 March: Nu. 1,30,000 more by 31 March earns the discount', function (): void {
    // The books here begin in January 2026, so the confirmation fee is received on 10 February: before the charge, held
    // in advance and applied when the charge is made (R161's companion ruling: the day received is what counts).
    ['pema' => $pema] = pdSchool('2026-01-01');
    pdPay($pema, 12_500, '2026-02-10');
    FeeDues::generate($pema, '2026-03-01');
    $charge = pdCharge($pema);
    expect(pdPlaced($charge))->toBe(['2026-02-10' => 'Nu. 12,500.00']);

    pdPay($pema, 130_000, '2026-03-20');

    expect(pdPlaced($charge))->toBe(['2026-02-10' => 'Nu. 12,500.00', '2026-03-20' => 'Nu. 130,000.00'])
        ->and(pdDiscounts($charge)[0][0] ?? null)->toBe('Nu. 7,500.00')
        ->and(Outstanding::ofCharge($charge)->format())->toBe('Nu. 0.00');
    pdWithin();
});

it('applies two held in-time lines in one pass, Nu. 12,500 of November and Nu. 1,37,500 of February: Nu. 1,42,500 lands on the charge, Nu. 7,500 stays in advance, and the discount is given', function (): void {
    ['pema' => $pema] = pdSchool('2026-01-01');
    pdPay($pema, 12_500, '2026-01-20');
    pdPay($pema, 137_500, '2026-02-20');

    FeeDues::generate($pema, '2026-03-01');
    $charge = pdCharge($pema);

    expect(pdPlaced($charge))->toBe(['2026-01-20' => 'Nu. 12,500.00', '2026-02-20' => 'Nu. 130,000.00'])
        ->and(pdAdvance($pema))->toBe('Nu. 7,500.00')
        ->and(pdDiscounts($charge)[0][0] ?? null)->toBe('Nu. 7,500.00')
        ->and(pdDiscounts($charge)[0][1] ?? null)->toBe('2026-03-01')
        ->and(Outstanding::ofCharge($charge)->format())->toBe('Nu. 0.00');
    pdWithin();
});

it('closes the charge for the rest of the pass once in-time money reaches the net price: a late held line in the same pass places nothing on it, and the discount is given', function (): void {
    ['pema' => $pema] = pdSchool();
    FeeDues::generate($pema, '2026-03-01');
    $charge = pdCharge($pema);
    // Both held by the clerk's empty split: Nu. 1,42,500 received on 20 March, Nu. 10,000 on 5 April.
    pdPay($pema, 142_500, '2026-03-20', []);
    pdPay($pema, 10_000, '2026-04-05', []);

    app(ApplyAdvance::class)->handle($pema->student_id, CarbonImmutable::parse('2026-04-10'));

    expect(pdPlaced($charge))->toBe(['2026-03-20' => 'Nu. 142,500.00'])
        ->and(pdAdvance($pema))->toBe('Nu. 10,000.00')
        ->and(pdDiscounts($charge)[0][1] ?? null)->toBe('2026-04-10')
        ->and(Outstanding::ofCharge($charge)->format())->toBe('Nu. 0.00');
    pdWithin();
});

it('gives nothing when Nu. 1,00,000 comes in March and Nu. 42,500 in April, and gives it when both parts come in March', function (): void {
    ['pema' => $pema, 'section' => $section] = pdSchool();
    FeeDues::generate($pema, '2026-03-01');
    pdPay($pema, 100_000, '2026-03-15');
    pdPay($pema, 42_500, '2026-04-02');
    expect(pdDiscounts(pdCharge($pema)))->toBe([])
        ->and(Outstanding::ofCharge(pdCharge($pema))->format())->toBe('Nu. 7,500.00');

    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-03-01');
    pdPay($karma, 100_000, '2026-03-10');
    expect(pdDiscounts(pdCharge($karma)))->toBe([]);
    pdPay($karma, 42_500, '2026-03-25');
    expect(pdDiscounts(pdCharge($karma))[0][1] ?? null)->toBe('2026-03-25')
        ->and(Outstanding::ofCharge(pdCharge($karma))->format())->toBe('Nu. 0.00');
    pdWithin();
});

/** $first enrolled with a sibling concession of $rate on tuition, charged on 1 March; the charge. */
function pdSibling(School $school, User $accountant, Section $section, string $first, string $rate): FeeCharge
{
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    $enrolment = FeeEnrolments::enrol($section, $first);
    FeeConcessions::approve($school, FeeConcessions::propose($enrolment, $rate, type: 'Sibling'), $principal, $accountant);
    FeeDues::generate($enrolment, '2026-03-01');

    return pdCharge($enrolment);
}

it('charges a second child Nu. 1,35,000: Nu. 1,50,000 less the 5% sibling concession Nu. 7,500 less Nu. 7,500 for paying in March', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'section' => $section] = pdSchool();
    $charge = pdSibling($school, $accountant, $section, 'Karma', '0.05');
    expect($charge->amount->format())->toBe('Nu. 150,000.00');

    FeePayments::record([[$charge->student_id, 135_000]], on: '2026-03-20', ref: 'MB-SIB-2');

    expect(Outstanding::ofCharge($charge)->format())->toBe('Nu. 0.00')
        ->and(pdDiscounts($charge)[0][0] ?? null)->toBe('Nu. 7,500.00')
        ->and(Outstanding::advancePerStudent()[$charge->student_id] ?? null)->toBeNull();
    pdWithin();
});

it('charges a third child Nu. 1,27,500: less 10%, Nu. 15,000, less Nu. 7,500', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'section' => $section] = pdSchool();
    $charge = pdSibling($school, $accountant, $section, 'Dawa', '0.10');

    FeePayments::record([[$charge->student_id, 127_500]], on: '2026-03-20', ref: 'MB-SIB-3');

    expect(Outstanding::ofCharge($charge)->format())->toBe('Nu. 0.00')
        ->and(pdDiscounts($charge)[0][0] ?? null)->toBe('Nu. 7,500.00');
    pdWithin();
});

it('never gives the discount twice, on a form sent twice or a second payment', function (): void {
    ['pema' => $pema] = pdSchool();
    FeeDues::generate($pema, '2026-03-01');
    $charge = pdCharge($pema);

    $form = FeePayments::input([[$pema->student_id, 142_500]], on: '2026-03-20', ref: 'MB-TWICE');
    $first = app(RecordPayment::class)->handle($form);
    $again = app(RecordPayment::class)->handle($form);
    pdPay($pema, 5_000, '2026-03-25');

    expect($again->id)->toBe($first->id)
        ->and(pdDiscounts($charge))->toHaveCount(1)
        ->and(pdAdvance($pema))->toBe('Nu. 5,000.00');
    pdWithin();
});

it('refuses a clerk\'s split that puts more than the net price on the charge from in-time money', function (): void {
    ['pema' => $pema] = pdSchool();
    FeeDues::generate($pema, '2026-03-01');
    $charge = pdCharge($pema);

    $over = [['chargeId' => $charge->id, 'amount' => Money::ngultrum(142_500)->plus(Money::chhetrum(1))]];
    expect(refusedWith(fn () => pdPay($pema, 150_000, '2026-03-20', $over)))->toBe('lines.0.allocation|fees.payment.split_over_outstanding');

    // Exactly the net price is taken, and earns the discount.
    pdPay($pema, 142_500, '2026-03-20', [['chargeId' => $charge->id, 'amount' => Money::ngultrum(142_500)]]);
    expect(pdDiscounts($charge))->toHaveCount(1);
    pdWithin();
});

it('gives the discount in the dues job through ApplyAdvance, with nobody signed in, under the name of the clerk who recorded the payment', function (): void {
    ['pema' => $pema, 'school' => $school, 'accountant' => $accountant] = pdSchool('2026-01-01');
    pdPay($pema, 142_500, '2026-02-10');

    ActsInSchool::none();
    ActsInSchool::as($school);
    FeeDues::generate($pema, '2026-03-01');

    expect(pdDiscounts(pdCharge($pema)))->toBe([['Nu. 7,500.00', '2026-03-01', $accountant->id]]);
    pdWithin();
});

it('counts the discount with concessions in "Fee income tied to the ledger", with a difference of nothing', function (): void {
    ['pema' => $pema] = pdSchool();
    FeeDues::generate($pema, '2026-03-01');
    pdPay($pema, 142_500, '2026-03-31');

    $rows = array_values([...app(ReportRegistry::class)->get(FeeReports::INCOME)->rows(['from' => '2026-01-01', 'to' => '2026-11-30'])]);
    $row = fn (string $name): array => array_values(array_filter($rows, fn (array $r): bool => ($r['name'] ?? null) === $name))[0] ?? [];
    $cell = fn (mixed $value): string => $value instanceof Money ? $value->format() : (string) (is_scalar($value) ? $value : '');

    expect($cell($row(FeeDues::head('TUI')->name)['concessions'] ?? null))->toBe('Nu. 7,500.00')
        ->and($cell($row((string) __('fees.reports.income.differences'))['difference'] ?? null))->toBe('Nu. 0.00');

    // "Concessions, refunds and write-offs" lists it by its own name, on the day given.
    $events = array_values(array_filter([...app(ReportRegistry::class)->get(FeeReports::ADJUSTMENTS)->rows(['from' => '2026-03-01', 'to' => '2026-03-31'])], fn (array $r): bool => isset($r['day'])));
    expect(array_map(fn (array $r): array => [$r['day'], $r['kind'], $cell($r['amount'])], $events))->toBe([['31 Mar 2026', 'Discount for paying in time', 'Nu. 7,500.00']]);
});

it('shows the charge settled, and the discount as its own row on the statement', function (): void {
    ['pema' => $pema] = pdSchool();
    FeeDues::generate($pema, '2026-03-01');
    $charge = pdCharge($pema);
    pdPay($pema, 142_500, '2026-03-31');

    expect(ChargeStatus::of(ChargeFactsReader::facts($charge->refresh()), CarbonImmutable::parse('2026-11-15'), 0))->toBe(ChargeState::Paid);

    // The student's fee page shows it charged in full and paid, nothing still owed.
    Livewire::test(StudentFees::class, ['student' => Student::query()->findOrFail($pema->student_id)])->assertOk()
        ->assertSeeInOrder([$charge->description, 'Nu. 150,000.00', 'Nu. 0.00', 'Paid']);

    $statement = StudentStatement::for(Student::query()->findOrFail($pema->student_id), null, null);
    $rows = array_map(fn ($row): array => [$row->kind, $row->credit->format()], $statement->rows);
    expect($rows)->toBe([['charge', 'Nu. 0.00'], ['plan_discount', 'Nu. 7,500.00'], ['payment', 'Nu. 142,500.00']])
        ->and($statement->rows[1]->description)->toBe(__('fees.statement.row.plan_discount', ['charge' => $charge->description]))
        ->and($statement->closing->format())->toBe('Nu. 0.00');
});

it('never settles a charge beyond its amount: allocations and adjustments in force stay within Nu. 1,50,000 in every case above', function (): void {
    ['pema' => $pema, 'section' => $section] = pdSchool('2026-01-01');
    // Paid in full in time; two held lines in one pass; late money; an in-time line and a late one in one pass.
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $dawa = FeeEnrolments::enrol($section, 'Dawa');
    $sonam = FeeEnrolments::enrol($section, 'Sonam');
    pdPay($karma, 12_500, '2026-01-20');
    pdPay($karma, 140_000, '2026-02-20');
    foreach ([$pema, $karma, $dawa, $sonam] as $enrolment) {
        FeeDues::generate($enrolment, '2026-03-01');
    }
    pdPay($pema, 150_000, '2026-03-20');
    pdPay($dawa, 149_000, '2026-04-02');
    pdPay($dawa, 3_000, '2026-04-03');
    pdPay($sonam, 142_500, '2026-03-20', []);
    pdPay($sonam, 9_000, '2026-04-05', []);
    app(ApplyAdvance::class)->handle($sonam->student_id, CarbonImmutable::parse('2026-04-10'));

    pdWithin();
    expect([count(pdDiscounts(pdCharge($pema))), count(pdDiscounts(pdCharge($karma))), count(pdDiscounts(pdCharge($dawa))), count(pdDiscounts(pdCharge($sonam)))])->toBe([1, 1, 0, 1])
        ->and(Outstanding::ofCharge(pdCharge($dawa))->format())->toBe('Nu. 0.00');
});

it('places in-time money as any other once late money stands on the charge: Nu. 5,000 of April, then Nu. 1,50,000 back-dated to March, settle it with nothing given and nothing left owed (R172)', function (): void {
    ['pema' => $pema] = pdSchool();
    FeeDues::generate($pema, '2026-03-01');
    $charge = pdCharge($pema);

    pdPay($pema, 5_000, '2026-04-05');
    pdPay($pema, 150_000, '2026-03-25');

    expect(pdPlaced($charge))->toBe(['2026-04-05' => 'Nu. 5,000.00', '2026-03-25' => 'Nu. 145,000.00'])
        ->and(pdDiscounts($charge))->toBe([])
        ->and(Outstanding::ofCharge($charge)->format())->toBe('Nu. 0.00')
        ->and(pdAdvance($pema))->toBe('Nu. 5,000.00');
    pdWithin();
});

it('offers the net price on the payment form for a day received in time, and the full price for a day after', function (): void {
    ['pema' => $pema] = pdSchool();
    FeeDues::generate($pema, '2026-03-01');
    Queue::fake();

    // Today, 15 November, is after the last day: Nu. 1,50,000 is owed.
    $screen = Livewire::test(Record::class)->call('choose', $pema->student_id)->assertSet('amount', '150000.00')
        ->assertSee('Nu. 150,000.00');
    // Received on 20 March, in time: the net price, Nu. 1,42,500, is what settles it.
    $screen->set('receivedOn', '2026-03-20')->assertSet('amount', '142500.00')->assertSee('Nu. 142,500.00')
        ->set('receivedOn', '2026-04-01')->assertSet('amount', '150000.00');
});

it('says beside "Owed" on the payment form when it is the price with a plan discount, in the deposit release form\'s words (pilot browser test, Major 8)', function (): void {
    ['pema' => $pema] = pdSchool();
    FeeDues::generate($pema, '2026-03-01');
    $hint = __('fees.deposit.owed_now_offer', ['offer' => PlanDiscountOffers::text(Money::ngultrum(7_500), CarbonImmutable::parse('2026-03-31'))]);

    // Received in time: owed is the net price, and the form says why.
    $screen = Livewire::test(Record::class)->call('choose', $pema->student_id)->set('receivedOn', '2026-03-20')
        ->assertSee(__('fees.payments.record.owed_total', ['total' => 'Nu. 142,500.00']))->assertSee($hint);
    // Received after the last day: the full price, and nothing said of a discount.
    $screen->set('receivedOn', '2026-04-01')->assertSee(__('fees.payments.record.owed_total', ['total' => 'Nu. 150,000.00']))->assertDontSee($hint);
});

it('says the plan discount beside "Owed" exactly while live() has an offer: in time, on its last day, past it, and with none (Major 8)', function (): void {
    ['pema' => $pema, 'section' => $section] = pdSchool();
    FeeDues::generate($pema, '2026-03-01');
    // Karma pays monthly: no offer on any charge.
    app(SaveSetting::class)->handle('fees.default_plan', 'monthly');
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-03-01');
    $hint = (string) __('fees.deposit.owed_now_offer', ['offer' => PlanDiscountOffers::text(Money::ngultrum(7_500), CarbonImmutable::parse('2026-03-31'))]);
    $hints = function (string $studentId, string $day): array {
        /** @var list<array{owedHint: string|null}> $rows */
        $rows = Livewire::test(Record::class)->call('choose', $studentId)->set('receivedOn', $day)->viewData('students');
        expect($rows)->toHaveCount(1);
        $byStudent = PlanDiscountOffers::byStudent([$studentId], CarbonImmutable::parse($day));

        return [$rows[0]['owedHint'], PlanDiscountOffers::owedNowHint($byStudent, $studentId)];
    };

    expect($hints($pema->student_id, '2026-03-20'))->toBe([$hint, $hint])
        ->and($hints($pema->student_id, '2026-03-31'))->toBe([$hint, $hint])
        ->and($hints($pema->student_id, '2026-04-01'))->toBe([null, null])
        ->and($hints($karma->student_id, '2026-03-20'))->toBe([null, null]);
});

it('takes no lock of its own: a payment that earns the discount, and an advance pass that does, lock as any other', function (): void {
    ['pema' => $pema, 'section' => $section] = pdSchool();
    FeeDues::generate($pema, '2026-03-01');
    $locks = LockOrder::record(fn () => pdPay($pema, 142_500, '2026-03-20'));
    expect($locks)->toBe(['students key share', 'fee_enrolments update', 'bank reference', 'fiscal_periods share'])
        ->and(pdDiscounts(pdCharge($pema)))->toHaveCount(1);

    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-03-01');
    pdPay($karma, 142_500, '2026-03-20', []);
    $locks = LockOrder::record(fn () => app(ApplyAdvance::class)->handle($karma->student_id, CarbonImmutable::parse('2026-03-25')));
    expect($locks)->toBe(['students key share', 'fee_enrolments update', 'fee_payments update', 'fiscal_periods share'])
        ->and(pdDiscounts(pdCharge($karma)))->toHaveCount(1);
});

it('never leaves a charge that can never be paid after a void: the void gives the discount, and the next payment gives nothing twice (F2.2 review I1)', function (): void {
    ['pema' => $pema, 'accountant' => $accountant] = pdSchool();
    FeeDues::generate($pema, '2026-03-01');
    $charge = pdCharge($pema);

    // Nu. 5,000 late (5 April), then Nu. 1,42,500 back-dated in time (25 March): all of it placed (R172), Nu. 2,500 owed.
    $late = pdPay($pema, 5_000, '2026-04-05');
    pdPay($pema, 142_500, '2026-03-25');
    expect(Outstanding::ofCharge($charge)->format())->toBe('Nu. 2,500.00')->and(pdDiscounts($charge))->toBe([]);

    // The late Nu. 5,000 voided: in-time money is the net price again. The void gives the discount (F2.3) on its last
    // day; the next payment, which also settles every charge of the student with an offer, finds it given.
    app(VoidPayment::class)->handle($late, 'Bounced');
    pdPay($pema, 1_000, '2026-11-15');
    expect(pdDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-04-05', $accountant->id]])
        ->and(Outstanding::ofCharge($charge)->format())->toBe('Nu. 0.00')
        ->and(pdAdvance($pema))->toBe('Nu. 1,000.00');
    pdWithin();
});

it('says on the fees tab what was taken off a charge, a concession and the discount for paying in time (pilot browser test, minor 13)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'section' => $section] = pdSchool();
    $charge = pdSibling($school, $accountant, $section, 'Karma', '0.05');
    $student = Student::query()->findOrFail($charge->student_id);
    Livewire::test(StudentFees::class, ['student' => $student])->assertSee('Concession: Nu. 7,500.00')->assertDontSee('Discount for paying in time: Nu. 7,500.00');

    FeePayments::record([[$charge->student_id, 135_000]], on: '2026-03-20', ref: 'MB-SIB-2');
    Livewire::test(StudentFees::class, ['student' => $student])
        ->assertSee(__('fees.student.taken_off', ['kind' => __('fees.statement.kind.concession'), 'amount' => 'Nu. 7,500.00']))
        ->assertSee('Concession: Nu. 7,500.00 · Discount for paying in time: Nu. 7,500.00');
});
