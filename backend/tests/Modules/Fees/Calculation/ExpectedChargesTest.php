<?php

declare(strict_types=1);

use App\Modules\Fees\Calculation\ExpectedCharge;
use App\Modules\Fees\Calculation\ExpectedCharges;
use App\Modules\Fees\Calculation\ExpectedConcession;
use App\Modules\Fees\Calculation\Input\AssignedHead;
use App\Modules\Fees\Calculation\Input\EnrolmentFacts;
use App\Modules\Fees\Calculation\Input\ExistingCharge;
use App\Modules\Fees\Calculation\Input\FeeConcessionFacts;
use App\Modules\Fees\Calculation\Input\FeeEnrolmentFacts;
use App\Modules\Fees\Calculation\Input\FeesStart;
use App\Modules\Fees\Calculation\Input\HeadFacts;
use App\Modules\Fees\Calculation\Input\InstalmentFacts;
use App\Modules\Fees\Calculation\Input\PlanFrom;
use App\Modules\Fees\Calculation\PriceBook;
use App\Modules\Fees\Calculation\PriceVersion;
use App\Modules\Fees\ConcessionMethod;
use App\Modules\Fees\FeeAppliesTo;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\PeriodKind;
use App\Modules\Fees\Support\DefaultCalendar;
use App\Modules\Fees\Support\FeesTemplate;
use App\Modules\People\EnrolmentStatus;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Money\Money;
use App\Platform\Money\RoundingMode;
use Carbon\CarbonImmutable;

// Worked examples on the template's Nu. 14,000 a month, over the pilot's fee year: March 2026 to February 2027,
// the default calendar (12 monthly, 2 half-yearly, 1 annual; issued on the 1st, due on the 10th), fees started in
// March 2026 unless a test says otherwise.

function ecDate(string $date): CarbonImmutable
{
    return CarbonImmutable::parse($date);
}

/** @return list<InstalmentFacts> the default calendar (D3's last issue month null, unless given), ids like `monthly-3` and `half_yearly-2` */
function ecCalendar(?int $lastIssueMonth = null): array
{
    $year = new AcademicYear(['starts_on' => '2026-03-01', 'ends_on' => '2026-12-31']);

    return array_map(fn (array $row): InstalmentFacts => new InstalmentFacts(
        $row['plan']->value.'-'.$row['seq'], $row['plan'], $row['covers_from'], $row['covers_to'], $row['issue_on'], $row['due_on'],
    ), DefaultCalendar::rows($year, $lastIssueMonth));
}

/** The template's tuition price (Nu. 14,000 a month). */
function ecTuition(): Money
{
    return Money::chhetrum(FeesTemplate::rows()['schedule']['lines'][0]['amount']);
}

/**
 * One version from March 2026: tuition at the template's price for every class, plus $lines ([id, head, class,
 * ngultrum]).
 *
 * @param  list<array{string, string, string|null, int}>  $lines
 * @param  array<string, string>  $rates
 */
function ecVersion(string $from = '2026-03-01', array $lines = [], array $rates = [], bool $tuition = true): PriceVersion
{
    $all = $tuition ? [['id' => 'tui-line', 'head_id' => 'tuition', 'class_id' => null, 'amount' => ecTuition()]] : [];
    foreach ($lines as [$id, $head, $class, $ngultrum]) {
        $all[] = ['id' => $id, 'head_id' => $head, 'class_id' => $class, 'amount' => Money::ngultrum($ngultrum)];
    }

    return new PriceVersion(ecDate($from), $all, $rates);
}

/** @return list<HeadFacts> the template's generated heads and one ad hoc head, in the school's order */
function ecHeads(): array
{
    return [
        new HeadFacts('tuition', FeeBasis::Plan, FeeAppliesTo::All),
        new HeadFacts('admission', FeeBasis::OnceOnAdmission, FeeAppliesTo::All),
        new HeadFacts('development', FeeBasis::OncePerYear, FeeAppliesTo::All),
        new HeadFacts('hostel', FeeBasis::Plan, FeeAppliesTo::Selected),
        new HeadFacts('enrichment', FeeBasis::AdHoc, FeeAppliesTo::All),
    ];
}

/**
 * The charges ExpectedCharges gives, for an active enrolment in class V billed the whole fee year on the monthly plan
 * unless the arguments say otherwise.
 *
 * @param  list<array{string, string}>  $plans  [plan, from]
 * @param  list<AssignedHead>  $assigned
 * @param  list<ExistingCharge>  $existing
 * @param  list<HeadFacts>|null  $heads
 * @param  list<InstalmentFacts>|null  $calendar
 * @param  list<FeeConcessionFacts>  $concessions
 * @return list<ExpectedCharge>
 */
function ecCharges(
    string|CarbonImmutable $asOf,
    array $plans = [['monthly', '2026-03-01']],
    EnrolmentStatus $status = EnrolmentStatus::Active,
    string|CarbonImmutable $joinedOn = '2026-03-01',
    ?string $leftOn = null,
    bool $firstEnrolment = true,
    string $billingFrom = '2026-03-01',
    string $billingTo = '2027-02-28',
    PeriodKind $kind = PeriodKind::FullYear,
    array $assigned = [],
    ?array $heads = null,
    ?PriceBook $prices = null,
    array $existing = [],
    string $startMonth = '2026-03-01',
    int $lateDays = 10,
    string $classId = 'class-v',
    RoundingMode $rounding = RoundingMode::HalfUpNgultrum,
    ?array $calendar = null,
    array $concessions = [],
    ?string $offerLastDay = null,
): array {
    return ExpectedCharges::for(
        new EnrolmentFacts($status, $joinedOn instanceof CarbonImmutable ? $joinedOn : ecDate($joinedOn), $leftOn === null ? null : ecDate($leftOn), $classId, $firstEnrolment,
            $offerLastDay === null ? null : ecDate($offerLastDay.' 18:30:00')),
        new FeeEnrolmentFacts(ecDate($billingFrom), ecDate($billingTo), $kind),
        array_map(fn (array $row): PlanFrom => new PlanFrom(FeePlan::from($row[0]), ecDate($row[1])), $plans),
        $assigned,
        $heads ?? ecHeads(),
        $prices ?? new PriceBook([ecVersion()]),
        $calendar ?? ecCalendar(),
        $existing,
        new FeesStart(ecDate($startMonth), $lateDays),
        $asOf instanceof CarbonImmutable ? $asOf : ecDate($asOf),
        $rounding,
        $concessions,
    );
}

/**
 * Each charge as [head, covers, months, instalment, amount].
 *
 * @param  list<ExpectedCharge>  $charges
 * @return list<array{string, string, int|null, string|null, string}>
 */
function ecRows(array $charges): array
{
    return array_map(fn (ExpectedCharge $c): array => [
        $c->headId, $c->coversFrom->toDateString().'..'.$c->coversTo->toDateString(), $c->months, $c->instalmentId, $c->amount->format(),
    ], $charges);
}

/**
 * Each charge as [issued on, due on].
 *
 * @param  list<ExpectedCharge>  $charges
 * @return list<array{string, string}>
 */
function ecDates(array $charges): array
{
    return array_map(fn (ExpectedCharge $c): array => [$c->issuedOn->toDateString(), $c->dueOn->toDateString()], $charges);
}

/**
 * The charges as GenerateDues would leave them: existing.
 *
 * @param  list<ExpectedCharge>  $charges
 * @return list<ExistingCharge>
 */
function ecExisting(array $charges): array
{
    return array_map(fn (ExpectedCharge $c): ExistingCharge => new ExistingCharge($c->headId, $c->coversFrom, $c->coversTo), $charges);
}

/**
 * The charges of $head alone.
 *
 * @param  list<ExpectedCharge>  $charges
 * @return list<ExpectedCharge>
 */
function ecOnly(string $head, array $charges): array
{
    return array_values(array_filter($charges, fn (ExpectedCharge $c): bool => $c->headId === $head));
}

function ecCovering(string $head, string $from, string $to): ExistingCharge
{
    return new ExistingCharge($head, ecDate($from), ecDate($to));
}

it('charges twelve monthly instalments as they fall due', function (): void {
    // Nothing before the first instalment's issue day; then each day's run, with what the last ones made, adds
    // that month's instalment, issued on its 1st and due on its 10th.
    expect(ecCharges('2026-02-28'))->toBe([]);

    $existing = [];
    $made = [];
    foreach (ecCalendar() as $instalment) {
        if ($instalment->plan !== FeePlan::Monthly) {
            continue;
        }
        $day = $instalment->issueOn->toDateString();
        $charges = ecCharges($day, existing: $existing);
        $month = $instalment->coversFrom;

        expect(ecRows($charges))->toBe([['tuition', $month->toDateString().'..'.$month->endOfMonth()->toDateString(), 1, $instalment->id, 'Nu. 14,000.00']])
            ->and(ecDates($charges))->toBe([[$day, $instalment->dueOn->toDateString()]])
            ->and($instalment->dueOn->day)->toBe(10);
        // The same day again adds nothing.
        expect(ecCharges($day, existing: [...$existing, ...ecExisting($charges)]))->toBe([]);

        $existing = [...$existing, ...ecExisting($charges)];
        $made = [...$made, ...$charges];
    }

    $first = $made[0];
    expect($made)->toHaveCount(12)
        ->and(Money::sum(array_map(fn (ExpectedCharge $c): Money => $c->amount, $made))->format())->toBe('Nu. 168,000.00')
        ->and($first->basis)->toBe(FeeBasis::Plan)
        ->and($first->scheduleLineId)->toBe('tui-line')
        ->and($first->unitAmount->format())->toBe('Nu. 14,000.00')
        ->and($first->descriptionKey())->toBe('fees.charge.plan')
        ->and(__($first->descriptionKey()))->not->toBe($first->descriptionKey());
});

it('a joiner in month five on half-yearly is charged two then six months', function (): void {
    // Joined in July (the fifth fee month), billed from July, on the half-yearly plan. The first half-year was
    // issued on 1 March: July and August are charged on the day they are entered, and due ten days on.
    $joiner = fn (string $asOf, ExistingCharge ...$existing): array => ecCharges(
        $asOf, plans: [['half_yearly', '2026-07-01']], joinedOn: '2026-07-06', billingFrom: '2026-07-01',
        existing: array_values($existing),
    );

    $first = $joiner('2026-07-06');
    expect(ecRows($first))->toBe([['tuition', '2026-07-01..2026-08-31', 2, 'half_yearly-1', 'Nu. 28,000.00']])
        ->and(ecDates($first))->toBe([['2026-07-06', '2026-07-16']])
        ->and($first[0]->unitAmount->format())->toBe('Nu. 14,000.00');

    // Nothing more until the second half-year is issued, which charges six months on time.
    expect($joiner('2026-08-31', ...ecExisting($first)))->toBe([]);
    $second = $joiner('2026-09-01', ...ecExisting($first));
    expect(ecRows($second))->toBe([['tuition', '2026-09-01..2027-02-28', 6, 'half_yearly-2', 'Nu. 84,000.00']])
        ->and(ecDates($second))->toBe([['2026-09-01', '2026-09-10']]);
});

it('prices a part instalment with the plan discount, rounded once', function (): void {
    // Half-yearly at 5% off: the joiner's two months are 28,000 x 0.95 = 26,600; with a month of Nu. 14,000.50 the
    // two months are 28,001 x 0.95 = 26,600.95, rounded once to Nu. 26,601 (ruling M2).
    $prices = new PriceBook([ecVersion(rates: ['half_yearly' => '0.05'])]);
    $odd = new PriceBook([new PriceVersion(ecDate('2026-03-01'), [
        ['id' => 'tui-odd', 'head_id' => 'tuition', 'class_id' => null, 'amount' => Money::chhetrum(1_400_050)],
    ], ['half_yearly' => '0.05'])]);
    $joiner = fn (PriceBook $prices, RoundingMode $rounding = RoundingMode::HalfUpNgultrum): array => ecRows(ecCharges(
        '2026-07-01', plans: [['half_yearly', '2026-07-01']], billingFrom: '2026-07-01', prices: $prices, classId: 'class-iv', rounding: $rounding,
    ));

    expect($joiner($prices))->toBe([['tuition', '2026-07-01..2026-08-31', 2, 'half_yearly-1', 'Nu. 26,600.00']])
        ->and($joiner($odd))->toBe([['tuition', '2026-07-01..2026-08-31', 2, 'half_yearly-1', 'Nu. 26,601.00']])
        ->and($joiner($odd, RoundingMode::DownNgultrum))->toBe([['tuition', '2026-07-01..2026-08-31', 2, 'half_yearly-1', 'Nu. 26,600.00']]);
});

it('a move from monthly to annual charges only the uncovered months', function (): void {
    // Four months paid monthly (March to June), then annual from July: the annual instalment charges July to
    // February, 8 x 14,000, and July's monthly instalment charges nothing.
    $paid = [];
    foreach (['03', '04', '05', '06'] as $month) {
        $paid[] = ecCovering('tuition', "2026-{$month}-01", ecDate("2026-{$month}-01")->endOfMonth()->toDateString());
    }

    $charges = ecCharges('2026-07-01', plans: [['monthly', '2026-03-01'], ['annual', '2026-07-01']], existing: $paid);

    expect(ecRows($charges))->toBe([['tuition', '2026-07-01..2027-02-28', 8, 'annual-1', 'Nu. 112,000.00']])
        // Issued on the day it is made, 1 July (ruling C5b R-c: never backdated to the annual row's 1 March); due ten
        // days from today.
        ->and(ecDates($charges))->toBe([['2026-07-01', '2026-07-11']]);

    // The plan rows may come in any order; the one in force is the latest on or before the month.
    expect(ecRows(ecCharges('2026-07-01', plans: [['annual', '2026-07-01'], ['monthly', '2026-03-01']], existing: $paid)))
        ->toBe([['tuition', '2026-07-01..2027-02-28', 8, 'annual-1', 'Nu. 112,000.00']]);
});

it('a voided enrolment is not charged', function (): void {
    expect(ecCharges('2027-02-01', status: EnrolmentStatus::Void))->toBe([])
        // The same enrolment, not void, is.
        ->and(ecCharges('2027-02-01', status: EnrolmentStatus::Active))->toHaveCount(12);
});

it('a fee enrolment marked not billed is not charged', function (): void {
    // R5: kept for locking and opening arrears; nothing generated, once heads included.
    expect(ecCharges('2027-02-01', kind: PeriodKind::NotBilled, prices: new PriceBook([ecVersion(lines: [['adm', 'admission', null, 5_000], ['dev', 'development', null, 2_000]])])))->toBe([]);

    foreach ([PeriodKind::FullYear, PeriodKind::FirstTerm, PeriodKind::SecondTerm, PeriodKind::Custom] as $kind) {
        expect(ecCharges('2026-03-01', kind: $kind))->toHaveCount(1);
    }
});

it('a leaver is not charged after the leaving month', function (): void {
    // Left on 15 June: March to June, the leaving month included (D22).
    $monthly = ecCharges('2026-12-01', status: EnrolmentStatus::Left, leftOn: '2026-06-15');
    expect(array_column(ecRows($monthly), 1))->toBe(['2026-03-01..2026-03-31', '2026-04-01..2026-04-30', '2026-05-01..2026-05-31', '2026-06-01..2026-06-30']);

    // On the annual plan, the year's one instalment charges the four months.
    expect(ecRows(ecCharges('2026-12-01', plans: [['annual', '2026-03-01']], status: EnrolmentStatus::Left, leftOn: '2026-06-15')))
        ->toBe([['tuition', '2026-03-01..2026-06-30', 4, 'annual-1', 'Nu. 56,000.00']]);

    // Leaving on the first of a month still charges that month.
    expect(ecRows(ecCharges('2026-12-01', plans: [['annual', '2026-03-01']], status: EnrolmentStatus::Left, leftOn: '2026-06-01'))[0][1])->toBe('2026-03-01..2026-06-30');
});

it('charges a student still attending, whose leaving day is recorded in advance, as the leaver they will be', function (): void {
    // Still active, leaving on 15 June (the accountant, 2026-12-21): the day stops the months after June from the
    // moment it is recorded, on either plan.
    $monthly = ecCharges('2026-12-01', status: EnrolmentStatus::Active, leftOn: '2026-06-15');
    expect(array_column(ecRows($monthly), 1))->toBe(['2026-03-01..2026-03-31', '2026-04-01..2026-04-30', '2026-05-01..2026-05-31', '2026-06-01..2026-06-30'])
        ->and(ecRows(ecCharges('2026-12-01', plans: [['annual', '2026-03-01']], status: EnrolmentStatus::Active, leftOn: '2026-06-15')))
        ->toBe([['tuition', '2026-03-01..2026-06-30', 4, 'annual-1', 'Nu. 56,000.00']])
        // With no day recorded, an active student is charged the whole year.
        ->and(ecRows(ecCharges('2026-12-01', plans: [['annual', '2026-03-01']], status: EnrolmentStatus::Active))[0][1])->toBe('2026-03-01..2027-02-28');
});

it('charges a completed enrolment its last fee months', function (): void {
    // Promoted on 20 December: the year's enrolment is completed (with that left_on, as People requires), and
    // January and February are still charged.
    $charged = [];
    foreach (['03', '04', '05', '06', '07', '08', '09', '10', '11', '12'] as $month) {
        $charged[] = ecCovering('tuition', "2026-{$month}-01", ecDate("2026-{$month}-01")->endOfMonth()->toDateString());
    }

    expect(ecRows(ecCharges('2027-01-01', status: EnrolmentStatus::Completed, leftOn: '2026-12-20', existing: $charged)))
        ->toBe([['tuition', '2027-01-01..2027-01-31', 1, 'monthly-11', 'Nu. 14,000.00']])
        ->and(ecRows(ecCharges('2027-02-01', status: EnrolmentStatus::Completed, leftOn: '2026-12-20', existing: $charged)))
        ->toBe([['tuition', '2027-01-01..2027-01-31', 1, 'monthly-11', 'Nu. 14,000.00'], ['tuition', '2027-02-01..2027-02-28', 1, 'monthly-12', 'Nu. 14,000.00']]);
});

it('no month before the fees start month is charged', function (): void {
    // Fees switched on in September: March to August came in as opening balances, whatever the billing period says.
    $monthly = ecCharges('2026-09-01', startMonth: '2026-09-01');
    expect(ecRows($monthly))->toBe([['tuition', '2026-09-01..2026-09-30', 1, 'monthly-7', 'Nu. 14,000.00']]);

    $halfYearly = ecCharges('2026-09-01', plans: [['half_yearly', '2026-03-01']], startMonth: '2026-09-01');
    expect(ecRows($halfYearly))->toBe([['tuition', '2026-09-01..2027-02-28', 6, 'half_yearly-2', 'Nu. 84,000.00']]);

    // Started in August, the annual instalment charges August on.
    expect(ecRows(ecCharges('2026-09-01', plans: [['annual', '2026-03-01']], startMonth: '2026-08-01')))
        ->toBe([['tuition', '2026-08-01..2027-02-28', 7, 'annual-1', 'Nu. 98,000.00']]);
});

it('a late-issued charge is not overdue on the day it is made', function (): void {
    // Entered on 20 April: March's and April's charges are made today and dated today (ruling C5b R-c: never
    // backdated), each due ten days on, not on its past 10th.
    $late = ecCharges('2026-04-20');
    expect(ecRows($late))->toBe([
        ['tuition', '2026-03-01..2026-03-31', 1, 'monthly-1', 'Nu. 14,000.00'],
        ['tuition', '2026-04-01..2026-04-30', 1, 'monthly-2', 'Nu. 14,000.00'],
    ])->and(ecDates($late))->toBe([['2026-04-20', '2026-04-30'], ['2026-04-20', '2026-04-30']]);

    // The days come from the setting.
    expect(ecDates(ecCharges('2026-04-20', lateDays: 15)))->toBe([['2026-04-20', '2026-05-05'], ['2026-04-20', '2026-05-05']]);

    // Made on its issue day it is on time; made a day late, still before its 10th by more than the days, it keeps
    // the 10th (the later of the two).
    expect(ecDates(ecCharges('2026-03-01')))->toBe([['2026-03-01', '2026-03-10']])
        ->and(ecDates(ecCharges('2026-03-02', lateDays: 3)))->toBe([['2026-03-02', '2026-03-10']])
        ->and(ecDates(ecCharges('2026-03-07', lateDays: 3)))->toBe([['2026-03-07', '2026-03-10']])
        ->and(ecDates(ecCharges('2026-03-08', lateDays: 3)))->toBe([['2026-03-08', '2026-03-11']]);
});

it('expects a charge from its row\'s issue day, never before the enrolment\'s first billable month', function (): void {
    // Rulings C5b R-a, R-c and I2. Fees started in August, annual plan (issued 1 March): nothing on 31 July, then the
    // August run charges August to February (and the year's development fee) on the day it is made, due ten days
    // on: the row's own day is past.
    $prices = new PriceBook([ecVersion(lines: [['dev-line', 'development', null, 5_000]])]);
    $august = fn (string $asOf): array => ecCharges($asOf, plans: [['annual', '2026-03-01']], joinedOn: '2026-08-01', billingFrom: '2026-08-01', startMonth: '2026-08-01', prices: $prices);
    expect($august('2026-07-31'))->toBe([]);
    expect(ecRows($august('2026-08-01')))->toBe([
        ['tuition', '2026-08-01..2027-02-28', 7, 'annual-1', 'Nu. 98,000.00'],
        ['development', '2026-08-01..2027-02-28', null, 'annual-1', 'Nu. 5,000.00'],
    ])->and(ecDates($august('2026-08-01')))->toBe([['2026-08-01', '2026-08-11'], ['2026-08-01', '2026-08-11']])
        ->and(ecDates($august('2026-08-05')))->toBe([['2026-08-05', '2026-08-15'], ['2026-08-05', '2026-08-15']]);

    // A June joiner on the half-yearly plan: March's row waits for June, then is charged on the day.
    $june = fn (string $asOf): array => ecCharges($asOf, plans: [['half_yearly', '2026-06-01']], joinedOn: '2026-06-01', billingFrom: '2026-06-01');
    expect($june('2026-05-31'))->toBe([])
        ->and(ecRows($june('2026-06-01')))->toBe([['tuition', '2026-06-01..2026-08-31', 3, 'half_yearly-1', 'Nu. 42,000.00']])
        ->and(ecDates($june('2026-06-01')))->toBe([['2026-06-01', '2026-06-11']]);

    // A plan changed in July from monthly to annual: the annual row's charge is dated the July run day, not 1 March.
    $paid = [];
    foreach (['03', '04', '05', '06'] as $month) {
        $paid[] = ecCovering('tuition', "2026-{$month}-01", ecDate("2026-{$month}-01")->endOfMonth()->toDateString());
    }
    expect(ecDates(ecCharges('2026-07-09', plans: [['monthly', '2026-03-01'], ['annual', '2026-07-01']], existing: $paid)))->toBe([['2026-07-09', '2026-07-19']]);

    // Billed ahead (D3, January and February with December): January's and February's rows are issued with
    // December's, on 1 December, and due on 10 December, all three.
    $ahead = ecCharges('2026-12-01', existing: ecExisting(ecCharges('2026-11-30')), calendar: ecCalendar(12));
    expect(ecRows($ahead))->toBe([
        ['tuition', '2026-12-01..2026-12-31', 1, 'monthly-10', 'Nu. 14,000.00'],
        ['tuition', '2027-01-01..2027-01-31', 1, 'monthly-11', 'Nu. 14,000.00'],
        ['tuition', '2027-02-01..2027-02-28', 1, 'monthly-12', 'Nu. 14,000.00'],
    ])->and(ecDates($ahead))->toBe([['2026-12-01', '2026-12-10'], ['2026-12-01', '2026-12-10'], ['2026-12-01', '2026-12-10']]);
});

it('a selected head is charged only when assigned', function (): void {
    $prices = new PriceBook([ecVersion(lines: [['hos', 'hostel', null, 9_000]])]);

    // Not assigned: tuition only.
    expect(ecRows(ecOnly('hostel', ecCharges('2026-10-01', prices: $prices))))->toBe([]);

    // Assigned June to August (both included), monthly: those three months.
    $summer = [new AssignedHead('hostel', ecDate('2026-06-01'), ecDate('2026-08-01'))];
    expect(array_column(ecRows(ecOnly('hostel', ecCharges('2026-10-01', assigned: $summer, prices: $prices))), 1))
        ->toBe(['2026-06-01..2026-06-30', '2026-07-01..2026-07-31', '2026-08-01..2026-08-31']);

    // On the annual plan, two spells make two charges, one per run of months; an open spell runs to the end.
    $spells = [new AssignedHead('hostel', ecDate('2026-06-01'), ecDate('2026-08-01')), new AssignedHead('hostel', ecDate('2026-11-01'), null)];
    expect(ecRows(ecOnly('hostel', ecCharges('2026-10-01', plans: [['annual', '2026-03-01']], assigned: $spells, prices: $prices))))->toBe([
        ['hostel', '2026-06-01..2026-08-31', 3, 'annual-1', 'Nu. 27,000.00'],
        ['hostel', '2026-11-01..2027-02-28', 4, 'annual-1', 'Nu. 36,000.00'],
    ]);

    // Another head's assignment does not count.
    $other = [new AssignedHead('mess', ecDate('2026-03-01'), null)];
    expect(ecRows(ecOnly('hostel', ecCharges('2026-10-01', assigned: $other, prices: $prices))))->toBe([]);
});

it('counts plans and assigned heads only within the billing period', function (): void {
    // Billed May to December: a plan row from before May is in force from May, one after December changes nothing,
    // and a head spell before the period charges nothing.
    $prices = new PriceBook([ecVersion(lines: [['hos', 'hostel', null, 9_000]])]);
    $charges = ecCharges(
        '2027-02-01', plans: [['annual', '2026-03-01'], ['monthly', '2027-01-01']], billingFrom: '2026-05-01', billingTo: '2026-12-31',
        assigned: [new AssignedHead('hostel', ecDate('2026-03-01'), ecDate('2026-04-01'))], prices: $prices,
    );
    expect(ecRows($charges))->toBe([['tuition', '2026-05-01..2026-12-31', 8, 'annual-1', 'Nu. 112,000.00']]);

    // With no plan row on or before the first billed month, the earliest row is the plan from billing_from (as the
    // fee screens show it, FeeEnrolmentView::planAt).
    expect(ecRows(ecCharges('2026-07-01', plans: [['half_yearly', '2026-06-01']], billingFrom: '2026-05-01')))
        ->toBe([['tuition', '2026-05-01..2026-08-31', 4, 'half_yearly-1', 'Nu. 56,000.00']])
        // And with no plan at all, no plan head is charged.
        ->and(ecCharges('2026-07-01', plans: []))->toBe([]);
});

it('charges each month at the price in force for it, and nothing without a price', function (): void {
    // A rise to Nu. 15,000 from September (phase C review I2, ruled: split): the annual instalment is two charges,
    // March to August at Nu. 14,000 and September to February at Nu. 15,000, as a monthly payer pays them;
    // September's monthly instalment at Nu. 15,000.
    $prices = new PriceBook([ecVersion(), ecVersion('2026-09-01', [['tui-sep', 'tuition', null, 15_000]], tuition: false)]);
    $annual = ecCharges('2026-03-01', plans: [['annual', '2026-03-01']], prices: $prices);
    expect(ecRows($annual))->toBe([
        ['tuition', '2026-03-01..2026-08-31', 6, 'annual-1', 'Nu. 84,000.00'],
        ['tuition', '2026-09-01..2027-02-28', 6, 'annual-1', 'Nu. 90,000.00'],
    ])
        ->and(array_map(fn (ExpectedCharge $c): array => [$c->scheduleLineId, $c->unitAmount->format()], $annual))
        ->toBe([['tui-line', 'Nu. 14,000.00'], ['tui-sep', 'Nu. 15,000.00']]);
    $september = ecCharges('2026-09-01', prices: $prices, existing: ecExisting(ecCharges('2026-08-01', prices: $prices)));
    expect(ecRows($september))->toBe([['tuition', '2026-09-01..2026-09-30', 1, 'monthly-7', 'Nu. 15,000.00']])
        ->and($september[0]->scheduleLineId)->toBe('tui-sep');

    // Each run is priced at its own first month: hostel priced only from September charges the annual plan's
    // November spell, not the June one.
    $hostelFromSeptember = new PriceBook([ecVersion(), ecVersion('2026-09-01', [['hos-sep', 'hostel', null, 9_000]])]);
    $spells = [new AssignedHead('hostel', ecDate('2026-06-01'), ecDate('2026-08-01')), new AssignedHead('hostel', ecDate('2026-11-01'), null)];
    expect(ecRows(ecOnly('hostel', ecCharges('2026-10-01', plans: [['annual', '2026-03-01']], assigned: $spells, prices: $hostelFromSeptember))))
        ->toBe([['hostel', '2026-11-01..2027-02-28', 4, 'annual-1', 'Nu. 36,000.00']]);

    // A class line wins over the every-class line.
    $classV = new PriceBook([ecVersion(lines: [['tui-v', 'tuition', 'class-v', 16_000]])]);
    expect(ecRows(ecCharges('2026-03-01', prices: $classV))[0][4])->toBe('Nu. 16,000.00')
        ->and(ecRows(ecCharges('2026-03-01', prices: $classV, classId: 'class-vi'))[0][4])->toBe('Nu. 14,000.00');

    // No price, no charge (D8); and a price that rounds to nothing charges nothing.
    expect(ecCharges('2026-03-01', prices: new PriceBook([])))->toBe([])
        ->and(ecCharges('2026-03-01', prices: new PriceBook([new PriceVersion(ecDate('2026-03-01'), [
            ['id' => 'tiny', 'head_id' => 'tuition', 'class_id' => null, 'amount' => Money::chhetrum(40)],
        ], [])])))->toBe([]);
});

it('prices an instalment as a monthly payer pays its months when the price changes inside it (phase C review I2)', function (): void {
    // The worked example: tuition Nu. 14,000, a version published in August makes it Nu. 15,000 from October. For
    // September to February a monthly payer is charged 14,000 + 5 × 15,000 = Nu. 89,000; a half-yearly payer the same,
    // as two charges of the second instalment, each priced, discounted and rounded on its own.
    $prices = new PriceBook([ecVersion(), ecVersion('2026-10-01', [['tui-oct', 'tuition', null, 15_000]], tuition: false)]);
    $half = ecOnly('tuition', ecCharges('2026-09-01', plans: [['half_yearly', '2026-03-01']], prices: $prices));
    $second = array_values(array_filter($half, fn (ExpectedCharge $c): bool => $c->instalmentId === 'half_yearly-2'));
    expect(ecRows($second))->toBe([
        ['tuition', '2026-09-01..2026-09-30', 1, 'half_yearly-2', 'Nu. 14,000.00'],
        ['tuition', '2026-10-01..2027-02-28', 5, 'half_yearly-2', 'Nu. 75,000.00'],
    ])
        ->and(Money::sum(array_map(fn (ExpectedCharge $c): Money => $c->amount, $second))->format())->toBe('Nu. 89,000.00')
        // Both charges are the instalment's: issued and due together.
        ->and(array_unique(array_map(fn (ExpectedCharge $c): string => $c->dueOn->toDateString(), $second)))->toBe(['2026-09-10']);
    $monthly = ecOnly('tuition', ecCharges('2027-02-01', prices: $prices));
    expect(Money::sum(array_map(fn (ExpectedCharge $c): Money => $c->amount, array_slice($monthly, 6)))->format())->toBe('Nu. 89,000.00');

    // The plan's rate changing alone splits too: 10% off half-yearly from October.
    $rate = new PriceBook([ecVersion(), ecVersion('2026-10-01', rates: ['half_yearly' => '0.1'])]);
    expect(array_slice(ecRows(ecCharges('2026-09-01', plans: [['half_yearly', '2026-03-01']], prices: $rate)), -2))->toBe([
        ['tuition', '2026-09-01..2026-09-30', 1, 'half_yearly-2', 'Nu. 14,000.00'],
        ['tuition', '2026-10-01..2027-02-28', 5, 'half_yearly-2', 'Nu. 63,000.00'],
    ]);

    // A new version that leaves the price and the rate as they were splits nothing: one charge, from its first
    // month's line.
    $same = new PriceBook([ecVersion(), ecVersion('2026-10-01', [['tui-same', 'tuition', null, 14_000]], tuition: false)]);
    $whole = array_slice(ecCharges('2026-09-01', plans: [['half_yearly', '2026-03-01']], prices: $same), -1);
    expect(ecRows($whole))->toBe([['tuition', '2026-09-01..2027-02-28', 6, 'half_yearly-2', 'Nu. 84,000.00']])
        ->and($whole[0]->scheduleLineId)->toBe('tui-line');

    // A change at the last month, and a gap (a month already charged) beside a change: each run is split where it
    // changes, and a gap still ends a run.
    $last = new PriceBook([ecVersion(), ecVersion('2027-02-01', [['tui-feb', 'tuition', null, 15_000]], tuition: false)]);
    expect(ecRows(ecCharges('2026-03-01', plans: [['annual', '2026-03-01']], prices: $last, existing: [ecCovering('tuition', '2026-06-01', '2026-06-30')])))->toBe([
        ['tuition', '2026-03-01..2026-05-31', 3, 'annual-1', 'Nu. 42,000.00'],
        ['tuition', '2026-07-01..2027-01-31', 7, 'annual-1', 'Nu. 98,000.00'],
        ['tuition', '2027-02-01..2027-02-28', 1, 'annual-1', 'Nu. 15,000.00'],
    ]);
});

it('charges the admission fee once, on the first enrolment only', function (): void {
    $prices = new PriceBook([ecVersion(lines: [['adm', 'admission', null, 5_000]])]);

    // With the first instalment: its dates, the whole price once, over the months billed.
    $charges = ecCharges('2026-03-01', prices: $prices);
    expect(ecRows($charges))->toBe([
        ['tuition', '2026-03-01..2026-03-31', 1, 'monthly-1', 'Nu. 14,000.00'],
        ['admission', '2026-03-01..2027-02-28', null, 'monthly-1', 'Nu. 5,000.00'],
    ])->and(ecDates($charges))->toBe([['2026-03-01', '2026-03-10'], ['2026-03-01', '2026-03-10']])
        ->and($charges[1]->basis)->toBe(FeeBasis::OnceOnAdmission)
        ->and($charges[1]->scheduleLineId)->toBe('adm')
        ->and($charges[1]->unitAmount->format())->toBe('Nu. 5,000.00')
        ->and($charges[1]->descriptionKey())->toBe('fees.charge.once_on_admission')
        ->and(__($charges[1]->descriptionKey()))->not->toBe($charges[1]->descriptionKey());

    // Another head's charge does not stand for it.
    expect(array_column(ecRows(ecCharges('2026-04-01', prices: $prices, existing: [ecCovering('tuition', '2026-03-01', '2026-03-31')])), 0))->toBe(['admission', 'tuition']);

    // Not on a later enrolment (promotion, re-admission), and never twice.
    expect(array_column(ecRows(ecCharges('2026-03-01', firstEnrolment: false, prices: $prices)), 0))->toBe(['tuition'])
        ->and(array_column(ecRows(ecCharges('2026-04-01', prices: $prices, existing: ecExisting($charges))), 0))->toBe(['tuition']);
});

it('charges a once-a-year head with the first instalment, and not to students already at the school at switch-on', function (): void {
    $prices = new PriceBook([ecVersion(lines: [['dev', 'development', null, 2_000]])]);

    // A May joiner on half-yearly: with the first half-year, which covers May.
    $joiner = ecCharges('2026-05-12', plans: [['half_yearly', '2026-05-01']], joinedOn: '2026-05-12', billingFrom: '2026-05-01', prices: $prices);
    expect(ecRows($joiner))->toBe([
        ['tuition', '2026-05-01..2026-08-31', 4, 'half_yearly-1', 'Nu. 56,000.00'],
        ['development', '2026-05-01..2027-02-28', null, 'half_yearly-1', 'Nu. 2,000.00'],
    ])->and($joiner[1]->basis)->toBe(FeeBasis::OncePerYear)
        ->and($joiner[1]->descriptionKey())->toBe('fees.charge.once_per_year')
        ->and(__($joiner[1]->descriptionKey()))->not->toBe($joiner[1]->descriptionKey())
        // Once a year: not again.
        ->and(array_column(ecRows(ecCharges('2026-09-01', plans: [['half_yearly', '2026-05-01']], joinedOn: '2026-05-12', billingFrom: '2026-05-01', prices: $prices, existing: ecExisting($joiner))), 0))->toBe(['tuition']);

    // On the monthly plan, with the first month's instalment, and not before it is issued.
    expect(array_column(ecRows(ecCharges('2026-04-30', joinedOn: '2026-04-20', billingFrom: '2026-05-01', prices: $prices)), 0))->toBe([])
        ->and(array_column(ecRows(ecCharges('2026-05-01', joinedOn: '2026-04-20', billingFrom: '2026-05-01', prices: $prices)), 3))->toBe(['monthly-3', 'monthly-3']);

    // The first instalment is that of the plan in force in the first month billed: monthly March, then annual.
    expect(ecRows(ecCharges('2026-03-01', plans: [['monthly', '2026-03-01'], ['annual', '2026-04-01']], prices: $prices)))->toBe([
        ['tuition', '2026-03-01..2026-03-31', 1, 'monthly-1', 'Nu. 14,000.00'],
        ['development', '2026-03-01..2027-02-28', null, 'monthly-1', 'Nu. 2,000.00'],
        ['tuition', '2026-04-01..2027-02-28', 11, 'annual-1', 'Nu. 154,000.00'],
    ]);

    // Fees switched on in September: a student who joined in March dealt with it in the old books, and gets
    // tuition only; one who joined on the first of September, or after, is charged it.
    expect(array_column(ecRows(ecCharges('2026-09-01', joinedOn: '2026-03-01', prices: $prices, startMonth: '2026-09-01')), 0))->toBe(['tuition'])
        ->and(array_column(ecRows(ecCharges('2026-09-01', joinedOn: '2026-08-31', prices: $prices, startMonth: '2026-09-01')), 0))->toBe(['tuition'])
        ->and(array_column(ecRows(ecCharges('2026-09-01', joinedOn: '2026-09-01', billingFrom: '2026-09-01', prices: $prices, startMonth: '2026-09-01')), 0))->toBe(['tuition', 'development']);

    // A selected once head only when assigned in the first month billed; an ad hoc head is never generated.
    $heads = [new HeadFacts('development', FeeBasis::OncePerYear, FeeAppliesTo::Selected), new HeadFacts('enrichment', FeeBasis::AdHoc, FeeAppliesTo::All)];
    $withAdHoc = new PriceBook([ecVersion(lines: [['dev', 'development', null, 2_000], ['enr', 'enrichment', null, 1_000]], tuition: false)]);
    expect(ecCharges('2026-03-01', heads: $heads, prices: $withAdHoc))->toBe([])
        ->and(ecCharges('2026-03-01', assigned: [new AssignedHead('development', ecDate('2026-04-01'), null)], heads: $heads, prices: $withAdHoc))->toBe([])
        ->and(array_column(ecRows(ecCharges('2026-03-01', assigned: [new AssignedHead('development', ecDate('2026-03-01'), null)], heads: $heads, prices: $withAdHoc)), 0))->toBe(['development'])
        // No price, no charge.
        ->and(ecCharges('2026-03-01', assigned: [new AssignedHead('development', ecDate('2026-03-01'), null)], heads: $heads))->toBe([]);
});

it('charges nothing that already exists', function (): void {
    $prices = new PriceBook([ecVersion(lines: [['adm', 'admission', null, 5_000], ['dev', 'development', null, 2_000]])]);
    $all = ecCharges('2027-02-01', prices: $prices);
    expect($all)->toHaveCount(14)
        ->and(ecCharges('2027-02-01', prices: $prices, existing: ecExisting($all)))->toBe([]);

    // A half-year charged earlier (a plan change back to monthly) covers its months for the monthly plan too; a
    // charge of another head, or one with no months, covers nothing.
    $charges = ecCharges('2026-10-01', existing: [
        ecCovering('tuition', '2026-03-01', '2026-08-31'),
        ecCovering('hostel', '2026-09-01', '2026-09-30'),
        new ExistingCharge('tuition', null, null),
    ]);
    expect(array_column(ecRows($charges), 1))->toBe(['2026-09-01..2026-09-30', '2026-10-01..2026-10-31']);

    // Months charged before (arrears, a cancelled charge) are never charged again, at either end of a charge.
    expect(ecRows(ecCharges('2026-03-01', plans: [['annual', '2026-03-01']], existing: [ecCovering('tuition', '2026-03-01', '2026-03-31'), ecCovering('tuition', '2027-02-01', '2027-02-28')])))
        ->toBe([['tuition', '2026-04-01..2027-01-31', 10, 'annual-1', 'Nu. 140,000.00']]);
});

it('charges a head priced mid-year from its first priced month, on every plan', function (): void {
    // Hostel assigned from March, first priced in a version from July (D8, ruling M3: a price arrives as a new
    // version from a later month). Every plan is charged July on: annual July to February in one charge,
    // half-yearly July and August with the first half and six months with the second, monthly each month.
    $prices = new PriceBook([ecVersion(), ecVersion('2026-07-01', [['hos-jul', 'hostel', null, 9_000]])]);
    $boarder = [new AssignedHead('hostel', ecDate('2026-03-01'), null)];

    expect(ecRows(ecOnly('hostel', ecCharges('2026-10-01', plans: [['annual', '2026-03-01']], assigned: $boarder, prices: $prices))))
        ->toBe([['hostel', '2026-07-01..2027-02-28', 8, 'annual-1', 'Nu. 72,000.00']])
        ->and(ecRows(ecOnly('hostel', ecCharges('2026-10-01', plans: [['half_yearly', '2026-03-01']], assigned: $boarder, prices: $prices))))
        ->toBe([['hostel', '2026-07-01..2026-08-31', 2, 'half_yearly-1', 'Nu. 18,000.00'], ['hostel', '2026-09-01..2027-02-28', 6, 'half_yearly-2', 'Nu. 54,000.00']])
        ->and(array_column(ecRows(ecOnly('hostel', ecCharges('2026-08-01', assigned: $boarder, prices: $prices))), 1))
        ->toBe(['2026-07-01..2026-07-31', '2026-08-01..2026-08-31']);

    // A head a later version leaves out is not charged for its months: the annual charge stops at August.
    $dropped = new PriceBook([ecVersion(lines: [['hos', 'hostel', null, 9_000]]), ecVersion('2026-09-01')]);
    expect(ecRows(ecOnly('hostel', ecCharges('2026-10-01', plans: [['annual', '2026-03-01']], assigned: $boarder, prices: $dropped))))
        ->toBe([['hostel', '2026-03-01..2026-08-31', 6, 'annual-1', 'Nu. 54,000.00']]);
});

it('compares calendar days, whatever the zone or time of the dates it is given', function (): void {
    // SchoolClock::today() is midnight in the school's zone (for Thimphu, 18:00 UTC the day before), and the job
    // runs at 02:00: both are 1 March, so March's instalment is issued that day and is on time, due on the 10th.
    foreach (['2026-03-01 00:00', '2026-03-01 02:00', '2026-03-01 23:59'] as $at) {
        $charges = ecCharges(CarbonImmutable::parse($at, 'Asia/Thimphu'));
        expect(ecDates($charges))->toBe([['2026-03-01', '2026-03-10']])
            // Returned as plain days.
            ->and($charges[0]->issuedOn->toIso8601String())->toBe('2026-03-01T00:00:00+00:00')
            ->and($charges[0]->dueOn->toIso8601String())->toBe('2026-03-10T00:00:00+00:00');
    }
    // The last moment of 28 February, school time, is still before it.
    expect(ecCharges(CarbonImmutable::parse('2026-02-28 23:59', 'Asia/Thimphu')))->toBe([]);

    // The inputs are days too: a September joiner's day, in the school's zone, is on the fees start month.
    $prices = new PriceBook([ecVersion(lines: [['dev', 'development', null, 2_000]])]);
    $joinedOn = CarbonImmutable::parse('2026-09-01 00:00', 'Asia/Thimphu');
    expect(array_column(ecRows(ecCharges('2026-09-01', joinedOn: $joinedOn, billingFrom: '2026-09-01', prices: $prices, startMonth: '2026-09-01')), 0))
        ->toBe(['tuition', 'development']);
});

/**
 * Each charge's concessions as [head, covers, [concession => amount, ...]].
 *
 * @param  list<ExpectedCharge>  $charges
 * @return list<array{string, string, array<string, string>}>
 */
function ecConcessions(array $charges): array
{
    return array_map(fn (ExpectedCharge $c): array => [
        $c->headId, $c->coversFrom->toDateString().'..'.$c->coversTo->toDateString(),
        array_merge(...array_map(fn (ExpectedConcession $a): array => [$a->concessionId => $a->amount->format()], $c->concessions)),
    ], $charges);
}

function ecConcession(string $id, string $rate, string $from = '2026-03-01', ?string $to = null, string $head = 'tuition'): FeeConcessionFacts
{
    return new FeeConcessionFacts($id, $head, ConcessionMethod::Percent, $rate, null, ecDate($from), $to === null ? null : ecDate($to));
}

it('writes the concessions in force for each new charge\'s first month with it', function (): void {
    // 25% from April, ended with June: April to June's tuition, not March's or July's.
    $charges = ecCharges('2026-07-01', concessions: [ecConcession('scholarship', '0.25', '2026-04-01', '2026-06-01')]);

    expect(ecConcessions($charges))->toBe([
        ['tuition', '2026-03-01..2026-03-31', []],
        ['tuition', '2026-04-01..2026-04-30', ['scholarship' => 'Nu. 3,500.00']],
        ['tuition', '2026-05-01..2026-05-31', ['scholarship' => 'Nu. 3,500.00']],
        ['tuition', '2026-06-01..2026-06-30', ['scholarship' => 'Nu. 3,500.00']],
        ['tuition', '2026-07-01..2026-07-31', []],
    ])
        // The charges keep their gross amounts.
        ->and(array_column(ecRows($charges), 4))->toBe(array_fill(0, 5, 'Nu. 14,000.00'));
});

it('caps the concessions on one charge at the charge, in the order given', function (): void {
    // 60% then 50% of Nu. 14,000: Nu. 8,400, then what is left, Nu. 5,600; a third has nothing left to take.
    $charges = ecCharges('2026-03-01', concessions: [
        ecConcession('staff', '0.6'), ecConcession('hardship', '0.5'), ecConcession('sibling', '0.1'),
    ]);

    expect(ecConcessions($charges))->toBe([['tuition', '2026-03-01..2026-03-31', ['staff' => 'Nu. 8,400.00', 'hardship' => 'Nu. 5,600.00']]]);
});

it('gives a concession only to its head, the once charges too', function (): void {
    $prices = new PriceBook([ecVersion(lines: [['dev-line', 'development', null, 3_000]])]);
    $charges = ecCharges('2026-03-01', prices: $prices, concessions: [ecConcession('dev', '0.5', head: 'development')]);

    expect(ecConcessions($charges))->toBe([
        ['tuition', '2026-03-01..2026-03-31', []],
        ['development', '2026-03-01..2027-02-28', ['dev' => 'Nu. 1,500.00']],
    ]);
});

it('applies no concession by itself: none given, none written', function (): void {
    // D12: no sibling discount is applied automatically.
    expect(array_merge(...array_map(fn (ExpectedCharge $c): array => $c->concessions, ecCharges('2027-02-01'))))->toBe([]);
});

/**
 * The pilot's prices (pilot plan F2.1): tuition at Nu. 12,500 a month for every class from $from, annual 5% off unless
 * $rates says otherwise, with $payBy (plan value => days).
 *
 * @param  array<string, string>  $rates
 * @param  array<string, int|null>  $payBy
 */
function ecPilot(string $from = '2026-03-01', array $rates = ['annual' => '0.05'], array $payBy = []): PriceVersion
{
    return new PriceVersion(ecDate($from), [['id' => 'tui-'.$from, 'head_id' => 'tuition', 'class_id' => null, 'amount' => Money::ngultrum(12_500)]], $rates, $payBy);
}

/**
 * Each charge's offer as [amount, rate, days], or null.
 *
 * @param  list<ExpectedCharge>  $charges
 * @return list<array{string, string, int}|null>
 */
function ecOffers(array $charges): array
{
    return array_map(fn (ExpectedCharge $c): ?array => $c->planDiscount === null ? null : [$c->planDiscount->format(), (string) $c->planDiscountRate, (int) $c->payByDays], $charges);
}

it('issues an annual charge at the full Nu. 1,50,000 with an offer of Nu. 7,500 when the plan term has pay_by_days', function (): void {
    $charges = ecOnly('tuition', ecCharges('2026-03-01', plans: [['annual', '2026-03-01']], prices: new PriceBook([ecPilot(payBy: ['annual' => 30])])));

    expect(ecRows($charges))->toBe([['tuition', '2026-03-01..2027-02-28', 12, 'annual-1', 'Nu. 150,000.00']])
        ->and(ecOffers($charges))->toBe([['Nu. 7,500.00', '0.050000', 30]])
        ->and($charges[0]->unitAmount->format())->toBe('Nu. 12,500.00');
});

it('issues it at Nu. 1,42,500 with no offer when pay_by_days is not set, as today', function (): void {
    foreach ([[], ['annual' => null]] as $payBy) {
        $charges = ecOnly('tuition', ecCharges('2026-03-01', plans: [['annual', '2026-03-01']], prices: new PriceBook([ecPilot(payBy: $payBy)])));
        expect(ecRows($charges))->toBe([['tuition', '2026-03-01..2027-02-28', 12, 'annual-1', 'Nu. 142,500.00']])
            ->and(ecOffers($charges))->toBe([null]);
    }

    // Days on a plan with no discount offer nothing (the database refuses such a term; the calculation ignores it).
    $none = ecOnly('tuition', ecCharges('2026-03-01', plans: [['annual', '2026-03-01']], prices: new PriceBook([ecPilot(rates: [], payBy: ['annual' => 30])])));
    expect(ecRows($none)[0][4])->toBe('Nu. 150,000.00')->and(ecOffers($none))->toBe([null]);
});

it('ends a run where the pay-by days in force change', function (): void {
    // The same price and rate all year, but from September the annual term asks for payment within 15 days: two
    // charges, each its months in full with its own offer. Days of 0 and none are told apart too.
    $split = fn (?int $after): array => ecOnly('tuition', ecCharges('2026-03-01', plans: [['annual', '2026-03-01']], prices: new PriceBook([
        ecPilot(payBy: ['annual' => 30]), ecPilot('2026-09-01', payBy: ['annual' => $after]),
    ])));

    expect(ecRows($split(15)))->toBe([
        ['tuition', '2026-03-01..2026-08-31', 6, 'annual-1', 'Nu. 75,000.00'],
        ['tuition', '2026-09-01..2027-02-28', 6, 'annual-1', 'Nu. 75,000.00'],
    ])
        ->and(ecOffers($split(15)))->toBe([['Nu. 3,750.00', '0.050000', 30], ['Nu. 3,750.00', '0.050000', 15]])
        ->and(ecOffers($split(0)))->toBe([['Nu. 3,750.00', '0.050000', 30], ['Nu. 3,750.00', '0.050000', 0]])
        // From September the discount is taken at issue again: the second part is Nu. 71,250, with no offer.
        ->and(ecRows($split(null))[1][4])->toBe('Nu. 71,250.00')
        ->and(ecOffers($split(null)))->toBe([['Nu. 3,750.00', '0.050000', 30], null])
        // The same days in both versions: one charge, as before.
        ->and(ecRows($split(30)))->toBe([['tuition', '2026-03-01..2027-02-28', 12, 'annual-1', 'Nu. 150,000.00']]);
});

it('gives each quarterly instalment its own offer, and writes none where the concessions leave the offer or less', function (): void {
    // Quarterly 5% within 30 days: each quarter Nu. 37,500 in full with an offer of Nu. 1,875.
    $quarters = ecOnly('tuition', ecCharges('2026-12-01', plans: [['quarterly', '2026-03-01']], prices: new PriceBook([ecPilot(rates: ['quarterly' => '0.05'], payBy: ['quarterly' => 30])])));
    expect(array_column(ecRows($quarters), 4))->toBe(['Nu. 37,500.00', 'Nu. 37,500.00', 'Nu. 37,500.00', 'Nu. 37,500.00'])
        ->and(ecOffers($quarters))->toBe(array_fill(0, 4, ['Nu. 1,875.00', '0.050000', 30]));

    // Annual with a scholarship (R43): at 95% Nu. 7,500 is left, exactly the offer, so none; at 94% Nu. 9,000, so the
    // whole Nu. 7,500 offer is written; 100% leaves nothing.
    $annual = fn (string $rate): ExpectedCharge => ecOnly('tuition', ecCharges('2026-03-01', plans: [['annual', '2026-03-01']], prices: new PriceBook([ecPilot(payBy: ['annual' => 30])]),
        concessions: [new FeeConcessionFacts('c-1', 'tuition', ConcessionMethod::Percent, $rate, null, ecDate('2026-03-01'), null)]))[0];
    expect(ecOffers([$annual('0.95'), $annual('0.94'), $annual('1'), $annual('0.96')]))->toBe([null, ['Nu. 7,500.00', '0.050000', 30], null, null])
        ->and($annual('0.95')->amount->format())->toBe('Nu. 150,000.00')
        ->and($annual('0.95')->concessions[0]->amount->format())->toBe('Nu. 142,500.00');
});

it('says an offer stands only above nothing and below what the concessions leave of the charge (R43, R156)', function (): void {
    $stands = fn (int $amount, int $conceded, int $discountChhetrum): bool => ExpectedCharge::offerStands(Money::ngultrum($amount),
        $conceded === 0 ? [] : [new ExpectedConcession('c-1', Money::ngultrum($conceded))], Money::chhetrum($discountChhetrum));

    expect($stands(150_000, 0, 750_000))->toBeTrue()
        // A discount of nothing, or of the whole charge, or of more: none.
        ->and($stands(150_000, 0, 0))->toBeFalse()
        ->and($stands(150_000, 0, 15_000_000))->toBeFalse()
        ->and($stands(150_000, 0, 14_999_999))->toBeTrue()
        // With concessions: below what they leave, one chhetrum under it stands, at it does not.
        ->and($stands(150_000, 142_500, 749_999))->toBeTrue()
        ->and($stands(150_000, 142_500, 750_000))->toBeFalse();
});

it('issues a pay-by charge whose discount rounds to nothing as without days, and nothing where its net rounds to nothing (F2.1 review F2)', function (): void {
    // 0.0001% of Nu. 1,50,000 is Nu. 0.15, which rounds to nothing: the full price, no offer, as with no days.
    $tiny = fn (?int $days): array => ecOnly('tuition', ecCharges('2026-03-01', plans: [['annual', '2026-03-01']], prices: new PriceBook([ecPilot(rates: ['annual' => '0.000001'], payBy: $days === null ? [] : ['annual' => $days])])));
    expect(ecRows($tiny(30)))->toBe(ecRows($tiny(null)))
        ->and(ecRows($tiny(30))[0][4])->toBe('Nu. 150,000.00')
        ->and(ecOffers($tiny(30)))->toBe([null]);

    // 99.9999% leaves Nu. 0.15 of the year, which rounds to nothing: nothing is issued, days or none.
    $most = fn (?int $days): array => ecOnly('tuition', ecCharges('2026-03-01', plans: [['annual', '2026-03-01']], prices: new PriceBook([ecPilot(rates: ['annual' => '0.999999'], payBy: $days === null ? [] : ['annual' => $days])])));
    expect($most(30))->toBe([])
        ->and($most(null))->toBe([]);
});

/*
 * The school's fixed last day for a discount to earn (`fees.plan_discount.last_day`; the pilot accountant's answers 1,
 * 3 and 4 of 21 December 2026: the year paid by 31 March earns 5%, and paying in full later in the year earns none).
 */

/**
 * @param  list<ExpectedCharge>  $charges
 * @return list<string>
 */
function ecAmounts(array $charges): array
{
    return array_map(fn (ExpectedCharge $c): string => $c->amount->format(), $charges);
}

it('ends every offer on the school\'s fixed last day, whatever day the charge is made on or before it', function (): void {
    $offer = fn (string $asOf): array => (function (ExpectedCharge $c): array {
        return [$c->amount->format(), $c->planDiscount?->format(), $c->payByDays, $c->planDiscountBy()?->toDateString()];
    })(ecOnly('tuition', ecCharges($asOf, plans: [['annual', '2026-03-01']], prices: new PriceBook([ecPilot(payBy: ['annual' => 30])]), offerLastDay: '2026-03-31'))[0]);

    // Made on its issue day, two days late, and on the last day itself (a time of day on either date changes nothing).
    expect($offer('2026-03-01'))->toBe(['Nu. 150,000.00', 'Nu. 7,500.00', 30, '2026-03-31'])
        ->and($offer('2026-03-03 23:00:00'))->toBe(['Nu. 150,000.00', 'Nu. 7,500.00', 28, '2026-03-31'])
        ->and($offer('2026-03-31'))->toBe(['Nu. 150,000.00', 'Nu. 7,500.00', 0, '2026-03-31']);
});

it('still writes the offer, ending on the fixed last day, on a charge made after it for a student billed from on or before it; a late joiner gets none (review I2)', function (): void {
    // The year first charged on 1 April and on 10 October: the full price, the offer's last day already past.
    foreach (['2026-04-01' => -1, '2026-10-10' => -193] as $asOf => $days) {
        $late = ecOnly('tuition', ecCharges($asOf, plans: [['annual', '2026-03-01']], prices: new PriceBook([ecPilot(payBy: ['annual' => 30])]), offerLastDay: '2026-03-31'));
        expect(ecAmounts($late))->toBe(['Nu. 150,000.00'])
            ->and(ecOffers($late))->toBe([['Nu. 7,500.00', '0.050000', $days]])
            ->and($late[0]->planDiscountBy()?->toDateString())->toBe('2026-03-31')
            ->and([$late[0]->months, $late[0]->coversFrom->toDateString(), $late[0]->coversTo->toDateString(), $late[0]->unitAmount->format()])->toBe([12, '2026-03-01', '2027-02-28', 'Nu. 12,500.00']);
    }

    // A student billed from the month of the last day, charged after it: still the offer.
    $march = ecOnly('tuition', ecCharges('2026-04-02', plans: [['annual', '2026-03-01']], joinedOn: '2026-03-31', prices: new PriceBook([ecPilot(payBy: ['annual' => 30])]), offerLastDay: '2026-03-31'));
    expect(ecOffers($march))->toBe([['Nu. 7,500.00', '0.050000', -2]]);

    // A student billed from April (the first month after the last day) or from July, on the yearly plan: the full
    // price of their months and no offer, on the day they join or later.
    foreach ([['2026-04-01', '2026-04-01', 'Nu. 137,500.00'], ['2026-07-01', '2026-07-10', 'Nu. 100,000.00'], ['2026-07-01', '2026-11-02', 'Nu. 100,000.00']] as [$from, $asOf, $amount]) {
        $joiner = ecOnly('tuition', ecCharges($asOf, plans: [['annual', $from]], joinedOn: $from, billingFrom: $from,
            prices: new PriceBook([ecPilot(payBy: ['annual' => 30])]), offerLastDay: '2026-03-31'));
        expect(ecAmounts($joiner))->toBe([$amount])
            ->and(ecOffers($joiner))->toBe([null]);
    }
});

it('lets the fixed last day govern a discount with no days too: never taken at issue, never past the day (review I3)', function (): void {
    // No days on the term, a last day set: the full price with the offer until the day, before it or after it.
    foreach (['2026-03-01' => 30, '2026-03-31' => 0, '2026-04-01' => -1] as $asOf => $days) {
        $earned = ecOnly('tuition', ecCharges($asOf, plans: [['annual', '2026-03-01']], prices: new PriceBook([ecPilot()]), offerLastDay: '2026-03-31'));
        expect(ecAmounts($earned))->toBe(['Nu. 150,000.00'])
            ->and(ecOffers($earned))->toBe([['Nu. 7,500.00', '0.050000', $days]])
            ->and($earned[0]->planDiscountBy()?->toDateString())->toBe('2026-03-31');
    }
    // A student who joins in July: the full price of the months, nothing off at issue and no offer.
    $joiner = ecOnly('tuition', ecCharges('2026-07-10', plans: [['annual', '2026-07-01']], joinedOn: '2026-07-10', billingFrom: '2026-07-01', prices: new PriceBook([ecPilot()]), offerLastDay: '2026-03-31'));
    expect(ecAmounts($joiner))->toBe(['Nu. 100,000.00'])->and(ecOffers($joiner))->toBe([null]);
    // A plan with no discount is not touched by the day.
    $none = ecOnly('tuition', ecCharges('2026-03-03', plans: [['annual', '2026-03-01']], prices: new PriceBook([ecPilot(rates: [])]), offerLastDay: '2026-03-31'));
    expect(ecAmounts($none))->toBe(['Nu. 150,000.00'])->and(ecOffers($none))->toBe([null]);

    // With a last day, the days in force no longer end a run: one charge for the year where the days change in June.
    $whole = ecOnly('tuition', ecCharges('2026-03-03', plans: [['annual', '2026-03-01']], prices: new PriceBook([ecPilot(payBy: ['annual' => 30]), ecPilot('2026-06-01', payBy: ['annual' => 10])]), offerLastDay: '2026-03-31'));
    expect(ecAmounts($whole))->toBe(['Nu. 150,000.00'])->and(ecOffers($whole))->toBe([['Nu. 7,500.00', '0.050000', 28]]);
});

it('leaves a discount taken when the charge is issued, and the days, alone at a school with no fixed last day', function (): void {
    // No days on the term: 5% off at issue.
    foreach (['2026-03-01', '2026-04-01'] as $asOf) {
        $taken = ecOnly('tuition', ecCharges($asOf, plans: [['annual', '2026-03-01']], prices: new PriceBook([ecPilot()])));
        expect(ecAmounts($taken))->toBe(['Nu. 142,500.00'])->and(ecOffers($taken))->toBe([null]);
    }
    // No fixed day: thirty days from the day the charge is made, as before.
    $days = ecOnly('tuition', ecCharges('2026-04-01', plans: [['annual', '2026-03-01']], prices: new PriceBook([ecPilot(payBy: ['annual' => 30])])));
    expect(ecOffers($days))->toBe([['Nu. 7,500.00', '0.050000', 30]])
        ->and($days[0]->planDiscountBy()?->toDateString())->toBe('2026-05-01');
});
