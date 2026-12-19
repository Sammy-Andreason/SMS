<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\AddAdHocCharge;
use App\Modules\Fees\Actions\CorrectClassPrice;
use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\SaveScheduleDraft;
use App\Modules\Fees\Actions\SetFeePlan;
use App\Modules\Fees\Actions\StartScheduleDraft;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Livewire\Schedule;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeSchedulePlanTerm;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\ScheduleStatus;
use App\Modules\Fees\Support\SchedulePrices;
use App\Modules\People\Actions\ChangeClass;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Ramsey\Uuid\Uuid;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;

/*
 * A plan discount that must be earned by paying in time (pilot plan F2.1; spec 6.1; rulings R29, R43): a schedule's
 * plan term may carry `pay_by_days`, and a charge of that plan is then issued at the full price and carries the
 * offer (amount, rate, last day). Giving the discount is F2.2's; here the offer is only written. The pilot's prices:
 * tuition Nu. 12,500 a month, annual 5% off if paid within 30 days.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * FeeDues' school with its first schedule published from March 2026 at tuition Nu. 12,500 a month for every class,
 * annual 5% off within $days days (none: taken at issue), and annual the school's default plan.
 *
 * @return array{school: School, year: AcademicYear, accountant: User, section: Section}
 */
function payBySchool(?int $days = 30): array
{
    $fixture = FeeDues::school(publish: false);
    $draft = FeeScheduleVersion::query()->where('academic_year_id', $fixture['year']->id)->with('terms')->sole();
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'),
        [['head_id' => FeeDues::head('TUI')->id, 'class_id' => null, 'amount' => Money::ngultrum(12_500)]],
        [...$draft->rates(), 'annual' => '0.05'], ['annual' => $days]);
    app(SaveSetting::class)->handle('fees.default_plan', 'annual');

    return $fixture;
}

function payByTuition(Enrolment $enrolment): FeeCharge
{
    return FeeCharge::query()->where('enrolment_id', $enrolment->id)->where('fee_head_id', FeeDues::head('TUI')->id)->sole();
}

/**
 * The charge's amount and offer as [amount, offer amount, rate, last day], each null where none.
 *
 * @return array{string, string|null, string|null, string|null}
 */
function payByOffer(FeeCharge $charge): array
{
    return [$charge->amount->format(), $charge->plan_discount_amount?->format(), $charge->plan_discount_rate, $charge->plan_discount_by?->toDateString()];
}

/**
 * The version's terms as plan => [rate, days].
 *
 * @return array<string, array{string, int|null}>
 */
function payByTerms(FeeScheduleVersion $version): array
{
    $terms = [];
    foreach (FeeSchedulePlanTerm::query()->where('fee_schedule_version_id', $version->id)->get() as $term) {
        $terms[$term->plan->value] = [$term->discount_rate, $term->pay_by_days];
    }
    ksort($terms);

    return $terms;
}

/**
 * A save of $draft as SaveScheduleDraft takes it, to run later.
 *
 * @param  list<array{head_id: string, class_id: string|null, amount: Money}>  $lines
 * @param  array<array-key, mixed>  $rates
 * @param  array<array-key, mixed>  $payBy
 */
function payBySave(FeeScheduleVersion $draft, array $lines, array $rates, array $payBy): Closure
{
    return function () use ($draft, $lines, $rates, $payBy): void {
        $typedRates = [];
        foreach ($rates as $plan => $rate) {
            $typedRates[(string) $plan] = is_string($rate) ? $rate : '';
        }
        $typedDays = [];
        foreach ($payBy as $plan => $days) {
            $typedDays[(string) $plan] = is_int($days) || is_string($days) ? $days : null;
        }
        app(SaveScheduleDraft::class)->handle($draft, $lines, $typedRates, $typedDays);
    };
}

it('saves 30 days on the annual term of a draft, copies it into the next draft, and refuses any change once published', function (): void {
    ['year' => $year] = FeeDues::school(publish: false);
    $draft = FeeScheduleVersion::query()->where('academic_year_id', $year->id)->sole();
    $lines = [['head_id' => FeeDues::head('TUI')->id, 'class_id' => null, 'amount' => Money::ngultrum(12_500)]];

    app(SaveScheduleDraft::class)->handle($draft, $lines, ['annual' => '0.05', 'quarterly' => '0.02'], ['annual' => 30, 'quarterly' => 0]);
    expect(payByTerms($draft))->toBe([
        'annual' => ['0.050000', 30], 'half_yearly' => ['0.000000', null], 'monthly' => ['0.000000', null], 'quarterly' => ['0.020000', 0],
    ]);

    // A plan the map leaves out keeps its days; one given null loses them.
    app(SaveScheduleDraft::class)->handle($draft, $lines, [], ['quarterly' => null]);
    expect(payByTerms($draft)['annual'])->toBe(['0.050000', 30])
        ->and(payByTerms($draft)['quarterly'])->toBe(['0.020000', null]);

    app(PublishSchedule::class)->handle($draft->refresh()->load('terms'), CarbonImmutable::parse('2026-03-01'), $lines, $draft->rates());
    expect(SchedulePrices::forYear($year->id)->payByDays(FeePlan::Annual, CarbonImmutable::parse('2026-03-01')))->toBe(30);

    $next = app(StartScheduleDraft::class)->handle($year);
    expect(payByTerms($next)['annual'])->toBe(['0.050000', 30]);

    // Published, the term is frozen, days and all (fee_schedule_plan_terms_published).
    $term = FeeSchedulePlanTerm::query()->where('fee_schedule_version_id', $draft->id)->where('plan', FeePlan::Annual)->sole();
    expectViolation(fn () => $term->forceFill(['pay_by_days' => 15])->save(), 'fee_schedule_plan_terms_published');
    expect(FeeScheduleVersion::query()->whereKey($draft->id)->sole()->status)->toBe(ScheduleStatus::Published);
});

it('refuses pay-by days without a discount, below 0 or above 366', function (): void {
    ['year' => $year] = FeeDues::school(publish: false);
    $draft = FeeScheduleVersion::query()->where('academic_year_id', $year->id)->sole();
    $lines = [['head_id' => FeeDues::head('TUI')->id, 'class_id' => null, 'amount' => Money::ngultrum(12_500)]];
    $save = fn (array $rates, array $payBy): Closure => payBySave($draft, $lines, $rates, $payBy);

    expect([
        refusedWith($save(['annual' => '0.05'], ['annual' => -1])),
        refusedWith($save(['annual' => '0.05'], ['annual' => 367])),
        refusedWith($save(['annual' => '0.05'], ['annual' => '30.5'])),
        refusedWith($save(['annual' => '0.05'], ['annual' => 'thirty'])),
        refusedWith($save(['annual' => '0'], ['annual' => 30])),
        // No rate given: the stored one (none) is the one the days would sit on.
        refusedWith($save([], ['half_yearly' => 30])),
        refusedWith($save([], ['weekly' => 30])),
    ])->toBe([
        'plan_pay_by.annual|fees.schedule.pay_by_invalid',
        'plan_pay_by.annual|fees.schedule.pay_by_invalid',
        'plan_pay_by.annual|fees.schedule.pay_by_invalid',
        'plan_pay_by.annual|fees.schedule.pay_by_invalid',
        'plan_pay_by.annual|fees.schedule.pay_by_needs_rate',
        'plan_pay_by.half_yearly|fees.schedule.pay_by_needs_rate',
        'plan_pay_by|fees.schedule.plan_invalid',
    ]);

    // The bounds are taken, as a whole number typed as text is.
    app(SaveScheduleDraft::class)->handle($draft, $lines, ['annual' => '0.05', 'quarterly' => '0.05'], ['annual' => 366, 'quarterly' => '0']);
    expect(payByTerms($draft)['annual'])->toBe(['0.050000', 366])
        ->and(payByTerms($draft)['quarterly'])->toBe(['0.050000', 0])
        // A discount taken off while its days stand is refused, not left to the database.
        ->and(refusedWith($save(['annual' => '0'], [])))->toBe('plan_pay_by.annual|fees.schedule.pay_by_needs_rate');
});

it('writes the offer on the charge: Nu. 7,500, rate 0.05, by 31 March 2026 for a charge issued on 1 March with 30 days', function (): void {
    ['section' => $section] = payBySchool();
    $pema = FeeEnrolments::enrol($section);
    FeeDues::generate($pema, '2026-03-01');

    $charge = payByTuition($pema);
    expect(payByOffer($charge))->toBe(['Nu. 150,000.00', 'Nu. 7,500.00', '0.050000', '2026-03-31'])
        ->and($charge->issued_on->toDateString())->toBe('2026-03-01')
        // The discount is not earned until paid in time: the whole Nu. 1,50,000 is owed.
        ->and(Outstanding::ofCharge($charge)->format())->toBe('Nu. 150,000.00')
        // What a deposit release's fees part may be while the offer is live is the net price, Nu. 1,42,500: money
        // received in time is never placed past it (final review A, N1; ruling R217).
        ->and(Outstanding::owedNow([$pema->student_id], CarbonImmutable::parse('2026-03-01'))[$pema->student_id]->format())->toBe('Nu. 142,500.00');

    // With no days on the term, as today: Nu. 1,42,500 and no offer.
    ActsInSchool::none();
    ['section' => $other] = payBySchool(null);
    $karma = FeeEnrolments::enrol($other, 'Karma');
    FeeDues::generate($karma, '2026-03-01');
    expect(payByOffer(payByTuition($karma)))->toBe(['Nu. 142,500.00', null, null, null]);
});

it('gives a late joiner whose charge is issued on 10 June until 10 July', function (): void {
    ['section' => $section] = payBySchool();
    $dawa = FeeEnrolments::enrol($section, 'Dawa', '2026-06-10');
    FeeDues::generate($dawa, '2026-06-10');

    // June to February, nine months: Nu. 1,12,500 in full, Nu. 5,625 off if paid by 10 July.
    expect(payByOffer(payByTuition($dawa)))->toBe(['Nu. 112,500.00', 'Nu. 5,625.00', '0.050000', '2026-07-10'])
        ->and(payByTuition($dawa)->issued_on->toDateString())->toBe('2026-06-10');
});

it('writes no offer on a charge a 100% scholarship covers, nor on one a 96% scholarship leaves Nu. 6,000 of (at or below the Nu. 7,500 offer); money received in March then settles that charge in full', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'section' => $section] = payBySchool();
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    $scholar = function (string $first, string $rate) use ($school, $section, $principal, $accountant): FeeCharge {
        $enrolment = FeeEnrolments::enrol($section, $first);
        FeeConcessions::approve($school, FeeConcessions::propose($enrolment, $rate), $principal, $accountant);
        FeeDues::generate($enrolment, '2026-03-01');

        return payByTuition($enrolment);
    };

    $whole = $scholar('Pema', '1');
    $most = $scholar('Karma', '0.96');
    $exactly = $scholar('Dawa', '0.95');
    expect(payByOffer($whole))->toBe(['Nu. 150,000.00', null, null, null])
        ->and(payByOffer($most))->toBe(['Nu. 150,000.00', null, null, null])
        // Nu. 7,500 left is the offer exactly: none either.
        ->and(payByOffer($exactly))->toBe(['Nu. 150,000.00', null, null, null])
        ->and(Outstanding::ofCharge($whole)->format())->toBe('Nu. 0.00')
        ->and(Outstanding::ofCharge($most)->format())->toBe('Nu. 6,000.00');

    // Owed at its amount less its concessions, with no discount to earn: Nu. 6,000 in March settles it.
    FeePayments::record([[$most->student_id, 6_000]], on: '2026-03-12');
    expect(Outstanding::ofCharge($most)->format())->toBe('Nu. 0.00');
});

it('writes the whole offer of Nu. 7,500 on a charge a 50% scholarship leaves Nu. 75,000 of: Nu. 67,500 in March settles it', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'section' => $section] = payBySchool();
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    $pema = FeeEnrolments::enrol($section);
    FeeConcessions::approve($school, FeeConcessions::propose($pema, '0.5'), $principal, $accountant);
    FeeDues::generate($pema, '2026-03-01');

    // The concession is half the full price; the offer is never cut down to fit.
    $charge = payByTuition($pema);
    expect(payByOffer($charge))->toBe(['Nu. 150,000.00', 'Nu. 7,500.00', '0.050000', '2026-03-31'])
        ->and(FeeConcessions::rows($pema)[0][2])->toBe(['Nu. 75,000.00']);

    // Nu. 67,500 in March is the net price: the discount is given (F2.2, SettlePlanDiscount) and nothing is owed.
    FeePayments::record([[$pema->student_id, 67_500]], on: '2026-03-12');
    expect(Outstanding::ofCharge($charge)->format())->toBe('Nu. 0.00');
});

it('prices a pay-by charge afresh at the full price for a class correction: the difference is full price against full price', function (): void {
    ['year' => $year, 'section' => $fiveA] = FeeDues::school(publish: false);
    $five = SchoolClass::query()->where('name', 'V')->sole();
    $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
    $sixA = sectionIn($year, $six, 'A');
    $draft = FeeScheduleVersion::query()->where('academic_year_id', $year->id)->with('terms')->sole();
    $tui = FeeDues::head('TUI');
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'), [
        ['head_id' => $tui->id, 'class_id' => $five->id, 'amount' => Money::ngultrum(12_500)],
        ['head_id' => $tui->id, 'class_id' => $six->id, 'amount' => Money::ngultrum(14_000)],
    ], [...$draft->rates(), 'annual' => '0.05'], ['annual' => 30]);

    // Annual from March, set today (15 November): the year's one charge, issued today in full, Nu. 1,50,000 at V's price.
    $pema = FeeEnrolments::enrol($fiveA);
    app(SetFeePlan::class)->handle($pema, FeePlan::Annual, CarbonImmutable::parse('2026-03-01'));
    $charge = payByTuition($pema);
    expect(payByOffer($charge))->toBe(['Nu. 150,000.00', 'Nu. 7,500.00', '0.050000', '2026-12-15']);

    // Moved to VI: VI's full Nu. 1,68,000 against V's full Nu. 1,50,000, for November to February (four of twelve):
    // Nu. 6,000 more (at issue it would be 1,59,600 against 1,42,500: Nu. 5,700). The difference is an ad hoc charge,
    // with no offer of its own.
    app(ChangeClass::class)->handle(Enrolment::query()->findOrFail($pema->id), $sixA);
    app(CorrectClassPrice::class)->handle($charge, 'Was in VI all along');
    $difference = FeeCharge::query()->where('source', 'ad_hoc')->sole();
    expect(payByOffer($difference))->toBe(['Nu. 6,000.00', null, null, null]);
});

/**
 * F2.1 review F1: V at Nu. 12,500 and VI at Nu. 14,000 a month from March, annual 5% off with $firstDays (null: at
 * issue); Pema annual from March in V, her one charge issued today (15 November); then a second version from December
 * with the same prices and $secondDays; Pema moved to VI and her charge corrected. The difference charge's amount.
 */
function payByCorrectedAcrossVersions(?int $firstDays, ?int $secondDays): string
{
    ['year' => $year, 'section' => $fiveA] = FeeDues::school(publish: false);
    $five = SchoolClass::query()->where('name', 'V')->sole();
    $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
    $sixA = sectionIn($year, $six, 'A');
    $draft = FeeScheduleVersion::query()->where('academic_year_id', $year->id)->with('terms')->sole();
    $tui = FeeDues::head('TUI');
    $lines = [
        ['head_id' => $tui->id, 'class_id' => $five->id, 'amount' => Money::ngultrum(12_500)],
        ['head_id' => $tui->id, 'class_id' => $six->id, 'amount' => Money::ngultrum(14_000)],
    ];
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'), $lines, [...$draft->rates(), 'annual' => '0.05'], ['annual' => $firstDays]);

    $pema = FeeEnrolments::enrol($fiveA);
    app(SetFeePlan::class)->handle($pema, FeePlan::Annual, CarbonImmutable::parse('2026-03-01'));
    $charge = payByTuition($pema);

    $next = app(StartScheduleDraft::class)->handle($year)->load('terms');
    app(PublishSchedule::class)->handle($next, CarbonImmutable::parse('2026-12-01'), $lines, $next->rates(), ['annual' => $secondDays]);

    app(ChangeClass::class)->handle(Enrolment::query()->findOrFail($pema->id), $sixA);
    app(CorrectClassPrice::class)->handle($charge, 'Was in VI all along');

    return FeeCharge::query()->where('source', 'ad_hoc')->sole()->amount->format();
}

it('prices a class correction afresh on the stored charge\'s footing across versions: at issue against at issue, full against full', function (): void {
    // A charge issued at Nu. 1,42,500 with the discount taken (no offer), corrected after a version with pay-by days
    // from December: November to February in VI, like for like, is November at Nu. 13,300 and December to February
    // at Nu. 39,900 (their full Nu. 42,000 less their Nu. 2,100 to earn), Nu. 53,200, against the charge's share of
    // Nu. 47,500: Nu. 5,700 (not the Nu. 7,800 of a full price against a discounted one).
    expect(payByCorrectedAcrossVersions(null, 30))->toBe('Nu. 5,700.00');
});

it('prices a class correction of a charge with an offer at the full price, though the later version takes the discount at issue', function (): void {
    ActsInSchool::none();
    // A charge issued at the full Nu. 1,50,000 with its offer, corrected after a version from December that takes the
    // discount at issue: November to February in VI at the full Nu. 14,000 a month, Nu. 56,000, against the charge's
    // share of Nu. 50,000: Nu. 6,000 (not the Nu. 3,900 of a discounted price against a full one).
    expect(payByCorrectedAcrossVersions(30, null))->toBe('Nu. 6,000.00');
});

it('issues a charge whose discount rounds to nothing as without days, and nothing where the net price rounds to nothing, and the run is never refused', function (): void {
    ['section' => $section, 'year' => $year] = FeeDues::school(publish: false);
    $draft = FeeScheduleVersion::query()->where('academic_year_id', $year->id)->with('terms')->sole();
    // A rate of 0.0001%: Nu. 0.15 off Nu. 1,50,000, which rounds to nothing.
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'),
        [['head_id' => FeeDues::head('TUI')->id, 'class_id' => null, 'amount' => Money::ngultrum(12_500)]],
        [...$draft->rates(), 'annual' => '0.000001', 'half_yearly' => '0.999999'], ['annual' => 30, 'half_yearly' => 30]);

    $pema = FeeEnrolments::enrol($section);
    app(SetFeePlan::class)->handle($pema, FeePlan::Annual, CarbonImmutable::parse('2026-03-01'));
    expect(payByOffer(payByTuition($pema)))->toBe(['Nu. 150,000.00', null, null, null]);

    // At 99.9999% half-yearly the net of six months (Nu. 0.075) rounds to nothing: nothing is issued, as with the
    // discount taken at issue, and the run goes through.
    $karma = FeeEnrolments::enrol($section, 'Karma');
    app(SetFeePlan::class)->handle($karma, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    expect(FeeCharge::query()->where('enrolment_id', $karma->id)->where('fee_head_id', FeeDues::head('TUI')->id)->count())->toBe(0);
});

it('writes no offer on a once charge, an ad hoc charge or an opening charge', function (): void {
    ['section' => $section] = payBySchool();
    $line = FeeDues::head('DEV');
    // A development fee for the year, priced in a second version from April with the same pay-by term.
    $draft = app(StartScheduleDraft::class)->handle(AcademicYear::query()->sole())->load(['lines', 'terms']);
    $lines = array_map(fn (array $l): array => ['head_id' => $l['head_id'], 'class_id' => $l['class_id'], 'amount' => $l['amount']], $draft->priceLines());
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-04-01'), [...$lines, ['head_id' => $line->id, 'class_id' => null, 'amount' => Money::ngultrum(3_000)]], $draft->rates());

    $pema = FeeEnrolments::enrol($section, 'Pema', '2026-04-01');
    FeeDues::generate($pema, '2026-04-01');
    app(AddAdHocCharge::class)->handle($pema->student_id, $pema->id, FeeDues::head('MIS')->id, Money::ngultrum(500), CarbonImmutable::parse('2026-11-20'), 'Field trip');

    // April to February, eleven months: Nu. 1,37,500 in full, with an offer of Nu. 6,875; the rest carry none.
    $charges = FeeCharge::query()->where('student_id', $pema->student_id)->with('head')->get();
    expect($charges->mapWithKeys(fn (FeeCharge $c): array => [$c->head->code => $c->plan_discount_amount?->format()])->all())
        ->toBe(['TUI' => 'Nu. 6,875.00', 'DEV' => null, 'MIS' => null]);

    // The database holds it too: an offer only on a plan charge issued from the schedule, whole or not at all, below
    // the charge, at a rate above nothing and below the whole.
    $offer = ['plan_discount_amount' => Money::ngultrum(10), 'plan_discount_rate' => '0.05', 'plan_discount_by' => '2026-12-15'];
    expectViolation(fn () => FeeCharge::factory()->create(['enrolment_id' => $pema->id, ...$offer]), 'fee_charges_plan_discount_on_plan_charge');
    expectViolation(fn () => FeeCharge::factory()->create(['enrolment_id' => $pema->id, 'plan_discount_rate' => '0.05']), 'fee_charges_plan_discount_offer_complete');
    $tuition = payByTuition($pema);
    $copy = fn (string $column, mixed $value): Closure => fn () => $tuition->replicate()->forceFill([$column => $value])->save();
    expectViolation($copy('plan_discount_amount', $tuition->amount), 'fee_charges_plan_discount_on_plan_charge');
    expectViolation($copy('plan_discount_rate', '1'), 'fee_charges_plan_discount_rate_range');
    expectViolation($copy('plan_discount_rate', '0'), 'fee_charges_plan_discount_rate_range');
    // An opening charge of a plan head (RecordOpeningArrears writes none) carries no offer either (review F3 b).
    expectViolation($copy('source', 'opening'), 'fee_charges_plan_discount_on_plan_charge');
});

it('shows "5%, if paid within 30 days" on the schedule screen, with the full price in the totals', function (): void {
    ['year' => $year] = FeeDues::school(publish: false);

    // The draft at Nu. 14,000 a month: annual 5% within 30 days is one instalment of the full Nu. 1,68,000, less
    // Nu. 8,400 if paid in time.
    $screen = Livewire::test(Schedule::class);
    $screen->set('planRates.annual', '5')
        ->set('planPayBy.annual', '30')
        ->assertSee(__('fees.schedule.instalments', ['count' => 1, 'amount' => 'Nu. 168,000.00']))
        ->assertSee(__('fees.schedule.less_if_paid_in_time', ['amount' => 'Nu. 8,400.00']))
        ->call('save')
        ->assertHasNoErrors();
    expect(payByTerms(FeeScheduleVersion::query()->where('academic_year_id', $year->id)->sole())['annual'])->toBe(['0.050000', 30]);

    // Blank days: taken at issue, Nu. 1,59,600, and nothing to earn.
    $screen->set('planPayBy.annual', '')
        ->assertSee(__('fees.schedule.instalments', ['count' => 1, 'amount' => 'Nu. 159,600.00']))
        ->assertDontSee(__('fees.schedule.less_if_paid_in_time', ['amount' => 'Nu. 8,400.00']));
    // Days typed on a blank rate: nothing to earn, so no "less Nu. 0.00" (review F3 c).
    $screen->set('planRates.annual', '')->set('planPayBy.annual', '30')
        ->assertSee(__('fees.schedule.instalments', ['count' => 1, 'amount' => 'Nu. 168,000.00']))
        ->assertDontSee(__('fees.schedule.less_if_paid_in_time', ['amount' => 'Nu. 0.00']));
    $screen->set('planRates.annual', '5');
    // Days that do not read are refused under their own field.
    $screen->set('planPayBy.annual', 'soon')->call('save')->assertHasErrors(['planPayBy.annual']);
    $screen->set('planPayBy.annual', '30')->set('planRates.monthly', '0')->set('planPayBy.monthly', '10')->call('save')->assertHasErrors(['planPayBy.monthly']);

    // Published, read-only.
    $screen->set('planPayBy.monthly', '')->call('askPublish')->call('publish')->assertHasNoErrors();
    Livewire::test(Schedule::class)
        ->assertSee(__('fees.schedule.discount_pay_by', ['rate' => '5', 'days' => 30]))
        ->assertSee(__('fees.schedule.less_if_paid_in_time', ['amount' => 'Nu. 8,400.00']));
});

/**
 * F2.2 review I2: V at Nu. 12,500 and VI at Nu. 14,000 a month from March, annual 5% off within 30 days; a second
 * version from December taking the discount at issue. Pema annual from March in $from with a 95% scholarship (so her
 * charge is issued at the full price with no offer: Nu. 7,500 or Nu. 8,400 left is not above the offer, R43); moved
 * to $to and corrected. The difference charge's amount (dearer) or the cancellation's (cheaper).
 */
function payByCorrected95(string $from, string $to, string $concession = '0.95', string $firstRate = '0.05', ?int $firstDays = 30): string
{
    ['school' => $school, 'accountant' => $accountant, 'year' => $year, 'section' => $fiveA] = FeeDues::school(publish: false);
    $five = SchoolClass::query()->where('name', 'V')->sole();
    $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
    $sections = ['V' => $fiveA, 'VI' => sectionIn($year, $six, 'A')];
    $draft = FeeScheduleVersion::query()->where('academic_year_id', $year->id)->with('terms')->sole();
    $tui = FeeDues::head('TUI');
    $lines = [
        ['head_id' => $tui->id, 'class_id' => $five->id, 'amount' => Money::ngultrum(12_500)],
        ['head_id' => $tui->id, 'class_id' => $six->id, 'amount' => Money::ngultrum(14_000)],
    ];
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'), $lines, [...$draft->rates(), 'annual' => $firstRate], ['annual' => $firstDays]);

    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    $pema = FeeEnrolments::enrol($sections[$from]);
    FeeConcessions::approve($school, FeeConcessions::propose($pema, $concession), $principal, $accountant);
    app(SetFeePlan::class)->handle($pema, FeePlan::Annual, CarbonImmutable::parse('2026-03-01'));
    $charge = payByTuition($pema);
    expect(payByOffer($charge)[1])->toBeNull();

    $next = app(StartScheduleDraft::class)->handle($year)->load('terms');
    app(PublishSchedule::class)->handle($next, CarbonImmutable::parse('2026-12-01'), $lines, [...$next->rates(), 'annual' => '0.05'], ['annual' => null]);

    app(ChangeClass::class)->handle(Enrolment::query()->findOrFail($pema->id), $sections[$to]);
    app(CorrectClassPrice::class)->handle($charge, 'Was in the other class all along');

    $difference = FeeCharge::query()->where('source', 'ad_hoc')->first();

    return ($difference === null ? FeeChargeAdjustment::query()->where('fee_charge_id', $charge->id)->where('kind', AdjustmentKind::Cancellation)->sole()->amount : $difference->amount)->format();
}

it('prices a class correction of a charge a 95% scholarship left with no offer at the full price, both ways (F2.2 review I2)', function (): void {
    // Issued at the full Nu. 1,50,000 (no offer: R43), so like for like is the full price: November to February in
    // VI, Nu. 56,000, against the charge's share of Nu. 50,000: Nu. 6,000 (not Nu. 3,200 against a discounted price).
    expect(payByCorrected95('V', 'VI'))->toBe('Nu. 6,000.00');
});

it('cancels Nu. 6,000 when a charge a 95% scholarship left with no offer moves to a cheaper class (F2.2 review I2)', function (): void {
    // VI's Nu. 1,68,000 issued in full (no offer); November to February is Nu. 56,000 of it, against V's full
    // Nu. 50,000: Nu. 6,000 cancelled (not Nu. 8,500 against a discounted price).
    expect(payByCorrected95('VI', 'V'))->toBe('Nu. 6,000.00');
});

it('keeps a class correction of a charge issued with no discount at all on its at-issue footing: the later version\'s discount at issue is generation\'s price now (F2.2 review I2, the rate 0 case)', function (): void {
    // Issued at the full Nu. 1,50,000 under a rate of 0 with no pay-by days (nothing to earn, nothing taken), then a
    // version from December taking 5% at issue; a 10% scholarship. November to February in VI is November at
    // Nu. 14,000 and December to February at Nu. 39,900, Nu. 53,900, against the charge's share of Nu. 50,000:
    // Nu. 3,900, as before the fix (the charge was not issued in full for an offer).
    expect(payByCorrected95('V', 'VI', '0.1', '0', null))->toBe('Nu. 3,900.00');
});

it('reads the charges with an offer in the order of their ids, however the table holds them (Z1: a fixed money seed replays the same)', function (): void {
    ['section' => $section] = payBySchool();
    $pema = FeeEnrolments::enrol($section);
    $karma = FeeEnrolments::enrol($section, 'Karma');
    // Karma's charge is written first but with ids dated a day ahead, so the table holds it before Pema's while its id
    // sorts after: a read with no order returns it first, as rows left by an earlier test in the same database can.
    Str::createUuidsUsing(fn () => Uuid::uuid7(new DateTimeImmutable('+1 day')));
    try {
        FeeDues::generate($karma, '2026-03-01');
    } finally {
        Str::createUuidsNormally();
    }
    FeeDues::generate($pema, '2026-03-01');
    $ids = [payByTuition($pema)->id, payByTuition($karma)->id];
    expect($ids[0] < $ids[1])->toBeTrue();
    // A plan that reads the table in its stored order (a larger table, or one with dead rows, is read so).
    DB::statement('set local enable_indexscan = off');
    DB::statement('set local enable_bitmapscan = off');
    DB::statement('set local enable_indexonlyscan = off');

    expect(array_keys(Outstanding::planDiscountFacts(array_reverse($ids))))->toBe($ids);
});

it('says on the schedule screen what 0 days to pay within means: only on the day the charge is issued (pilot browser test, minor 23)', function (): void {
    FeeDues::school(publish: false);

    Livewire::test(Schedule::class)->assertSee(__('fees.schedule.pay_by_hint'))
        ->assertSee('0: only money received on the day the charge is issued earns it.');
});
