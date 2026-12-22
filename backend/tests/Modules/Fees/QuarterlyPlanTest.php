<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\CreateFeeCalendar;
use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\RecreateFeeCalendar;
use App\Modules\Fees\Actions\SetFeePlan;
use App\Modules\Fees\Actions\SettleLeaver;
use App\Modules\Fees\Actions\StartScheduleDraft;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Livewire\Calendar;
use App\Modules\Fees\Livewire\FeeSetup;
use App\Modules\Fees\Livewire\FeeStatus as FeeStatusScreen;
use App\Modules\Fees\Livewire\Schedule;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeEnrolmentPlan;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Models\FeeSchedulePlanTerm;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\Queries\FeeStatusFilter;
use App\Modules\Fees\ScheduleStatus;
use App\Modules\Fees\Support\FeesTemplate;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeCalendars;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * FeeDues' school with its first schedule published from March 2026 at tuition Nu. 12,500 a month (the pilot's
 * price), at $rates. With $withoutQuarterly the draft's quarterly term is taken away first, so the version is
 * published as one made before quarterly existed: no term for it.
 *
 * @param  array<string, string>  $rates
 * @return array{year: AcademicYear, section: Section}
 */
function quarterlySchool(array $rates = [], bool $withoutQuarterly = false): array
{
    ['year' => $year, 'section' => $section] = FeeDues::school(publish: false);
    $draft = FeeScheduleVersion::query()->where('academic_year_id', $year->id)->with('terms')->sole();
    if ($withoutQuarterly) {
        FeeSchedulePlanTerm::query()->where('fee_schedule_version_id', $draft->id)->where('plan', FeePlan::Quarterly)->sole()->delete();
        $draft->load('terms');
    }
    $lines = [['head_id' => FeeDues::head('TUI')->id, 'class_id' => null, 'amount' => Money::ngultrum(12_500)]];
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'), $lines, [...$draft->rates(), ...$rates]);

    return ['year' => $year, 'section' => $section];
}

/**
 * $year's quarterly rows as [covers_from, covers_to, issue_on, due_on], in seq order.
 *
 * @return list<array{string, string, string, string}>
 */
function quarterlyRows(AcademicYear $year): array
{
    return array_values(FeePlanInstalment::query()->where('academic_year_id', $year->id)->where('plan', FeePlan::Quarterly)->orderBy('seq')->get()
        ->map(fn (FeePlanInstalment $row): array => [$row->covers_from->toDateString(), $row->covers_to->toDateString(), $row->issue_on->toDateString(), $row->due_on->toDateString()])
        ->all());
}

/** A pupil of $section on the quarterly plan from March, charged through December (the fourth quarter's issue). */
function quarterlyPayer(Section $section): Enrolment
{
    $pema = FeeEnrolments::enrol($section);
    app(SetFeePlan::class)->handle($pema, FeePlan::Quarterly, CarbonImmutable::parse('2026-03-01'));
    FeeDues::generate($pema, '2026-12-01');

    return $pema;
}

it('has four plans, monthly, quarterly, half-yearly and annual, each with its label', function (): void {
    expect(array_map(fn (FeePlan $plan): string => $plan->value, FeePlan::cases()))->toBe(['monthly', 'quarterly', 'half_yearly', 'annual'])
        ->and(array_map(fn (FeePlan $plan): string => __('fees.plan.'.$plan->value), FeePlan::cases()))->toBe(['Monthly', 'Quarterly', 'Half-yearly', 'Annual'])
        ->and(FeesTemplate::rows()['calendar']['plans'])->toBe(['monthly' => [12, 1], 'quarterly' => [4, 3], 'half_yearly' => [2, 6], 'annual' => [1, 12]]);
});

it('writes 19 calendar rows for a new year: 12 monthly, 4 quarterly of three months, 2 half-yearly, 1 annual, each quarterly row issued on the 1st and due on the 10th of its first month', function (): void {
    $year = FeeCalendars::year()['year'];
    app(CreateFeeCalendar::class)->handle($year, null);

    $count = fn (FeePlan $plan): int => FeePlanInstalment::query()->where('academic_year_id', $year->id)->where('plan', $plan)->count();
    expect(FeePlanInstalment::query()->count())->toBe(19)
        ->and(AuditEvent::query()->where('action', 'fees.instalment.created')->count())->toBe(19)
        ->and(array_map($count, FeePlan::cases()))->toBe([12, 4, 2, 1])
        ->and(quarterlyRows($year))->toBe([
            ['2026-03-01', '2026-05-31', '2026-03-01', '2026-03-10'],
            ['2026-06-01', '2026-08-31', '2026-06-01', '2026-06-10'],
            ['2026-09-01', '2026-11-30', '2026-09-01', '2026-09-10'],
            ['2026-12-01', '2027-02-28', '2026-12-01', '2026-12-10'],
        ]);
});

it('charges a quarterly payer Nu. 37,500 four times, Nu. 1,50,000 for the year at Nu. 12,500 a month', function (): void {
    ['section' => $section] = quarterlySchool();
    $pema = quarterlyPayer($section);

    expect(array_map(fn (array $row): array => array_slice($row, 0, 4), FeeDues::rows($pema)))->toBe([
        ['TUI', '2026-03-01..2026-05-31', 3, 'Nu. 37,500.00'],
        ['TUI', '2026-06-01..2026-08-31', 3, 'Nu. 37,500.00'],
        ['TUI', '2026-09-01..2026-11-30', 3, 'Nu. 37,500.00'],
        ['TUI', '2026-12-01..2027-02-28', 3, 'Nu. 37,500.00'],
    ])
        ->and(FeeDues::total($pema)->format())->toBe('Nu. 150,000.00')
        // The fourth quarter is issued on its own day, the 1st of December, and due on the 10th.
        ->and(array_slice(FeeDues::rows($pema)[3], 4))->toBe(['2026-12-01', '2026-12-10']);
});

it('gives quarterly no discount in the standard template, and none in a version published before it existed', function (): void {
    expect(FeesTemplate::rows()['schedule']['plan_terms'])->toBe(['monthly' => '0', 'quarterly' => '0', 'half_yearly' => '0', 'annual' => '0']);

    // A version with no quarterly term, whose other plans carry a discount: quarterly takes none of theirs.
    ['year' => $year, 'section' => $section] = quarterlySchool(['half_yearly' => '0.05', 'annual' => '0.1'], withoutQuarterly: true);
    $published = FeeScheduleVersion::query()->where('academic_year_id', $year->id)->where('status', ScheduleStatus::Published)->sole();
    expect($published->rates())->not->toHaveKey('quarterly');

    $pema = quarterlyPayer($section);
    expect(array_column(FeeDues::rows($pema), 3))->toBe(array_fill(0, 4, 'Nu. 37,500.00'));
});

it('accepts quarterly for fees.default_plan and refuses an unknown plan', function (): void {
    FeeDues::school();

    app(SaveSetting::class)->handle('fees.default_plan', 'quarterly');
    expect(app(Settings::class)->string('fees.default_plan'))->toBe('quarterly')
        ->and(refusedWith(fn () => app(SaveSetting::class)->handle('fees.default_plan', 'weekly')))->toBe('fees.default_plan|settings.invalid')
        ->and(app(Settings::class)->string('fees.default_plan'))->toBe('quarterly');
});

it('lets the three plan tables hold quarterly and still refuses "weekly" at the database', function (): void {
    ['year' => $year, 'section' => $section] = quarterlySchool();
    quarterlyPayer($section);

    // Each table holds a quarterly row, written by the Actions.
    expect(FeeSchedulePlanTerm::query()->where('plan', FeePlan::Quarterly)->count())->toBe(1)
        ->and(FeePlanInstalment::query()->where('plan', FeePlan::Quarterly)->count())->toBe(4)
        ->and(FeeEnrolmentPlan::query()->where('plan', FeePlan::Quarterly)->count())->toBe(1);

    // A plan no enum has is refused by each table's CHECK, below the model's cast. Rows charged or published are
    // frozen by their own triggers first, so the instalment tried is an unused monthly one and the term a new draft's.
    $draft = app(StartScheduleDraft::class)->handle($year);
    expectViolation(fn () => DB::table('fee_plan_instalments')->where('plan', 'monthly')->where('seq', 1)->update(['plan' => 'weekly']), 'fee_plan_instalments_plan_check');
    expectViolation(fn () => DB::table('fee_enrolment_plans')->where('plan', 'quarterly')->update(['plan' => 'weekly']), 'fee_enrolment_plans_plan_check');
    expectViolation(fn () => DB::table('fee_schedule_plan_terms')->where('fee_schedule_version_id', $draft->id)->where('plan', 'quarterly')->update(['plan' => 'weekly']), 'fee_schedule_plan_terms_plan_check');
});

it('adds the four quarterly rows when an unused 15-row calendar is recreated', function (): void {
    $year = FeeCalendars::year()['year'];
    app(CreateFeeCalendar::class)->handle($year, null);
    // A calendar made before quarterly existed: its fifteen rows only.
    FeePlanInstalment::query()->where('plan', FeePlan::Quarterly)->get()->each(fn (FeePlanInstalment $row) => $row->delete());
    $ids = FeePlanInstalment::query()->orderBy('id')->pluck('id')->all();
    expect($ids)->toHaveCount(15);

    $created = AuditEvent::query()->where('action', 'fees.instalment.created')->count();
    app(RecreateFeeCalendar::class)->handle($year, null);

    // The fifteen kept as they were, the four quarterly rows created beside them.
    expect(FeePlanInstalment::query()->whereIn('id', $ids)->count())->toBe(15)
        ->and(FeePlanInstalment::query()->count())->toBe(19)
        ->and(AuditEvent::query()->where('action', 'fees.instalment.created')->count() - $created)->toBe(4)
        ->and(array_column(quarterlyRows($year), 0))->toBe(['2026-03-01', '2026-06-01', '2026-09-01', '2026-12-01']);
});

it('shows four plans on the schedule, the calendar, fee setup and the fee status filter', function (): void {
    ['section' => $section] = FeeDues::school();
    $labels = ['monthly' => 'Monthly', 'quarterly' => 'Quarterly', 'half_yearly' => 'Half-yearly', 'annual' => 'Annual'];

    // The schedule: a discount for each plan, and quarterly's 4 x Nu. 42,000 at the template's Nu. 14,000.
    Livewire::test(Schedule::class)
        ->assertViewHas('planLabels', $labels)
        ->assertSee(__('fees.schedule.discount_for', ['plan' => 'Quarterly']))
        ->assertSee(__('fees.schedule.instalments', ['count' => 4, 'amount' => 'Nu. 42,000.00']));

    // The calendar: a table per plan, quarterly's four rows among them.
    Livewire::test(Calendar::class)
        ->assertViewHas('plans', fn (array $plans): bool => array_combine(array_keys($plans), array_column($plans, 'label')) === $labels)
        ->assertSee(['March 2026 to May 2026', 'June 2026 to August 2026', 'September 2026 to November 2026', 'December 2026 to February 2027']);

    // Fee setup offers it, and the fee status filter offers and keeps it.
    Livewire::test(FeeSetup::class)->set('section', $section->id)->assertViewHas('planOptions', $labels);
    Livewire::test(FeeStatusScreen::class)->assertViewHas('plans', $labels);
    expect(FeeStatusFilter::from(['plan' => 'quarterly'])?->plan)->toBe('quarterly');
});

it('charges a quarterly payer who joins mid-quarter only the months left in it first (pilot plan F1.2, the controller\'s extra a)', function (): void {
    ['section' => $section] = quarterlySchool();
    $tashi = FeeEnrolments::enrol($section, 'Tashi', '2026-04-15');
    app(SetFeePlan::class)->handle($tashi, FeePlan::Quarterly, CarbonImmutable::parse('2026-03-01'));
    FeeDues::generate($tashi, '2026-12-01');

    expect(array_map(fn (array $row): array => array_slice($row, 0, 4), array_values(array_filter(FeeDues::rows($tashi), fn (array $row): bool => $row[0] === 'TUI'))))->toBe([
        ['TUI', '2026-04-01..2026-05-31', 2, 'Nu. 25,000.00'],
        ['TUI', '2026-06-01..2026-08-31', 3, 'Nu. 37,500.00'],
        ['TUI', '2026-09-01..2026-11-30', 3, 'Nu. 37,500.00'],
        ['TUI', '2026-12-01..2027-02-28', 3, 'Nu. 37,500.00'],
    ]);
});

it('cancels a quarterly leaver\'s months after the month they leave, inside a charged quarter and the next (pilot plan F1.2, the controller\'s extra a)', function (): void {
    ['section' => $section] = quarterlySchool();
    $pema = quarterlyPayer($section);
    [, , $autumn, $winter] = FeeCharge::query()->where('enrolment_id', $pema->id)->where('fee_head_id', FeeDues::head('TUI')->id)->orderBy('covers_from')->get()->all();

    // Leaving on 10 October keeps October: November goes from the September to November quarter, and the whole
    // December to February quarter, each by month.
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-10-10'], Student::query()->findOrFail($pema->student_id));
    app(SettleLeaver::class)->handle(FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole(), 'Left on 10 October');

    $cancelled = FeeChargeAdjustment::query()->where('kind', AdjustmentKind::Cancellation)->orderBy('months_from')->get()
        ->map(fn (FeeChargeAdjustment $a): array => [$a->fee_charge_id, $a->amount->format(), $a->months_from?->toDateString()])->all();
    expect($cancelled)->toBe([[$autumn->id, 'Nu. 12,500.00', '2026-11-01'], [$winter->id, 'Nu. 37,500.00', '2026-12-01']]);
});

it('refuses a change to or from quarterly inside a charged quarter, and takes it from the next month not charged (pilot plan F1.2, the controller\'s extra a)', function (): void {
    ['section' => $section] = quarterlySchool();
    // Charged through the September to November quarter, as of 15 November.
    $pema = FeeEnrolments::enrol($section);
    app(SetFeePlan::class)->handle($pema, FeePlan::Quarterly, CarbonImmutable::parse('2026-03-01'));
    // Monthly, charged March to November.
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-11-15');

    expect(refusedWith(fn () => app(SetFeePlan::class)->handle($pema, FeePlan::Monthly, CarbonImmutable::parse('2026-10-01'))))->toBe('from_month|fees.enrolment.month_charged')
        ->and(refusedWith(fn () => app(SetFeePlan::class)->handle($karma, FeePlan::Quarterly, CarbonImmutable::parse('2026-11-01'))))->toBe('from_month|fees.enrolment.month_charged');

    // From December, the first month not charged: Pema monthly, Karma on the December to February quarter.
    app(SetFeePlan::class)->handle($pema, FeePlan::Monthly, CarbonImmutable::parse('2026-12-01'));
    app(SetFeePlan::class)->handle($karma, FeePlan::Quarterly, CarbonImmutable::parse('2026-12-01'));
    FeeDues::generate($pema, '2026-12-01');
    FeeDues::generate($karma, '2026-12-01');

    $last = fn (Enrolment $enrolment): array => array_slice(array_values(array_filter(FeeDues::rows($enrolment), fn (array $row): bool => $row[0] === 'TUI'))[count(array_filter(FeeDues::rows($enrolment), fn (array $row): bool => $row[0] === 'TUI')) - 1], 1, 3);
    expect($last($pema))->toBe(['2026-12-01..2026-12-31', 1, 'Nu. 12,500.00'])
        ->and($last($karma))->toBe(['2026-12-01..2027-02-28', 3, 'Nu. 37,500.00']);
});

it('issues each quarter on its own first day, due on the 10th, when the dues run reaches it (ledger m31)', function (): void {
    Carbon::setTestNow('2026-03-01 10:00:00');
    ['section' => $section] = quarterlySchool();
    $pema = FeeEnrolments::enrol($section);
    app(SetFeePlan::class)->handle($pema, FeePlan::Quarterly, CarbonImmutable::parse('2026-03-01'));
    foreach (['2026-03-01', '2026-06-01', '2026-09-01', '2026-12-01'] as $day) {
        Carbon::setTestNow($day.' 10:00:00');
        FeeDues::generate($pema, $day);
    }

    expect(array_map(fn (array $row): array => [$row[1], ...array_slice($row, 4)], FeeDues::rows($pema)))->toBe([
        ['2026-03-01..2026-05-31', '2026-03-01', '2026-03-10'],
        ['2026-06-01..2026-08-31', '2026-06-01', '2026-06-10'],
        ['2026-09-01..2026-11-30', '2026-09-01', '2026-09-10'],
        ['2026-12-01..2027-02-28', '2026-12-01', '2026-12-10'],
    ]);
});

it('takes quarterly from January inside the December to February quarter: December stays monthly, January and February are one charge of two months (pilot browser test, minor 20)', function (): void {
    Carbon::setTestNow('2026-12-18 10:00:00');
    ['section' => $section] = quarterlySchool();
    // Monthly, charged March to December by 18 December.
    $sangay = FeeEnrolments::enrol($section, 'Sangay');
    FeeDues::generate($sangay, '2026-12-18');

    // Quarterly from January is accepted (January is not charged yet), and the run that day charges January and
    // February at once, under the quarter's row: nothing is left unbilled, nothing is billed twice.
    app(SetFeePlan::class)->handle($sangay, FeePlan::Quarterly, CarbonImmutable::parse('2027-01-01'));
    FeeDues::generate($sangay, '2026-12-18');
    $tuition = array_values(array_filter(FeeDues::rows($sangay), fn (array $row): bool => $row[0] === 'TUI'));
    expect(array_map(fn (array $row): array => array_slice($row, 1, 3), array_slice($tuition, -2)))->toBe([
        ['2026-12-01..2026-12-31', 1, 'Nu. 12,500.00'],
        ['2027-01-01..2027-02-28', 2, 'Nu. 25,000.00'],
    ])->and(count($tuition))->toBe(11);

    // The January and February runs make nothing more.
    FeeDues::generate($sangay, '2027-01-01');
    FeeDues::generate($sangay, '2027-02-01');
    expect(count(array_filter(FeeDues::rows($sangay), fn (array $row): bool => $row[0] === 'TUI')))->toBe(11);
});

it('keeps a family on the yearly plan once the year is charged, paid or not: every month of the year is refused, in plain words (the accountant\'s answer 18)', function (): void {
    ['section' => $section] = quarterlySchool();
    $unpaid = FeeEnrolments::enrol($section);
    $paid = FeeEnrolments::enrol($section, 'Karma');
    foreach ([$unpaid, $paid] as $enrolment) {
        app(SetFeePlan::class)->handle($enrolment, FeePlan::Annual, CarbonImmutable::parse('2026-03-01'));
    }
    FeePayments::record([[$paid->student_id, 150_000]]);

    foreach ([$unpaid, $paid] as $enrolment) {
        foreach (['2026-03-01', '2026-07-01', '2027-02-01'] as $month) {
            expect(refusedWith(fn () => app(SetFeePlan::class)->handle($enrolment, FeePlan::Quarterly, CarbonImmutable::parse($month))))->toBe('from_month|fees.enrolment.month_charged');
        }
    }
    expect(__('fees.enrolment.month_charged'))->toContain('A year charged in one sum on the yearly plan has no such month')
        ->and(__('fees.setup.month_charged_for', ['name' => 'Karma']))->toContain('A year charged in one sum on the yearly plan has no such month');
});
