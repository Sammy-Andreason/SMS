<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Livewire\Calendar;
use App\Modules\Fees\Livewire\Schedule;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\Support\PlanDiscountLastDay;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;

/*
 * One fixed last day for every family to earn a discount by paying in time (`fees.plan_discount.last_day`; the pilot
 * accountant's answers 1, 3 and 4 of 21 December 2026): the year's fee of Nu. 1,50,000 paid by 31 March earns 5%,
 * Nu. 7,500; paying in full later in the year earns nothing. The pilot's prices: tuition Nu. 12,500 a month, the
 * yearly plan 5% off when paid in time.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * FeeDues' school with the pilot's schedule from March 2026, the yearly plan the default (5%, within $days days;
 * null: no days on the term), and $lastDay the school's fixed last day (null: none).
 *
 * @return array{school: School, section: Section}
 */
function pldSchool(?string $lastDay = '03-31', ?int $days = 30): array
{
    $fixture = FeeDues::school(publish: false);
    $draft = FeeScheduleVersion::query()->where('academic_year_id', $fixture['year']->id)->with('terms')->sole();
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'),
        [['head_id' => FeeDues::head('TUI')->id, 'class_id' => null, 'amount' => Money::ngultrum(12_500)]],
        [...$draft->rates(), 'annual' => '0.05'], $days === null ? [] : ['annual' => $days]);
    app(SaveSetting::class)->handle('fees.default_plan', 'annual');
    if ($lastDay !== null) {
        app(SaveSetting::class)->handle(PlanDiscountLastDay::SETTING, $lastDay);
    }

    return ['school' => $fixture['school'], 'section' => $fixture['section']];
}

/**
 * $enrolment's tuition charge as [amount, the offer, its last day, the discount given, still owed].
 *
 * @return array{string, string|null, string|null, string, string}
 */
function pldCharge(Enrolment $enrolment): array
{
    $charge = FeeCharge::query()->where('enrolment_id', $enrolment->id)->where('fee_head_id', FeeDues::head('TUI')->id)->sole();
    $given = Money::sum(FeeChargeAdjustment::query()->where('fee_charge_id', $charge->id)->where('kind', AdjustmentKind::PlanDiscount)->get()
        ->map(fn (FeeChargeAdjustment $a): Money => $a->amount)->all());

    return [$charge->amount->format(), $charge->plan_discount_amount?->format(), $charge->plan_discount_by?->toDateString(), $given->format(), Outstanding::ofCharge($charge)->format()];
}

it('has no fixed last day until the school sets one, and takes a day and a month only', function (): void {
    ['school' => $school] = pldSchool(null);
    $saved = fn (): ?string => (function (): ?string {
        app(Settings::class)->fresh(PlanDiscountLastDay::SETTING);

        return PlanDiscountLastDay::stored();
    })();
    expect($saved())->toBeNull();

    app(SaveSetting::class)->handle(PlanDiscountLastDay::SETTING, '03-31');
    expect($saved())->toBe('03-31')
        ->and(PlanDiscountLastDay::label('03-31'))->toBe('31 March')
        ->and(PlanDiscountLastDay::inYear(CarbonImmutable::parse('2026-03-01'), $saved())?->toDateString())->toBe('2026-03-31')
        ->and(PlanDiscountLastDay::inYear(CarbonImmutable::parse('2026-03-01'), null))->toBeNull();
    // Every day of a year but 29 February, by a pattern (accountant round 2 review, M8): the ends of the months hold.
    foreach (['01-01', '01-31', '02-28', '04-30', '09-30', '10-09', '11-30', '12-31', '03-31'] as $right) {
        app(SaveSetting::class)->handle(PlanDiscountLastDay::SETTING, $right);
        expect($saved())->toBe($right);
    }
    foreach (['02-30', '02-29', '3-31', '31-03', '13-01', '31 March', '04-31', '06-31', '09-31', '11-31', '00-10', '01-00', '01-32', '03-311', "03-31\n"] as $wrong) {
        expect(refusedWith(fn () => app(SaveSetting::class)->handle(PlanDiscountLastDay::SETTING, $wrong)))->toBe(PlanDiscountLastDay::SETTING.'|settings.invalid');
    }
    expect($saved())->toBe('03-31');
    app(SaveSetting::class)->handle(PlanDiscountLastDay::SETTING, '');
    expect($saved())->toBeNull();

    // A principal holds no fees.setup.manage.
    ActsInSchool::signedIn($school, FeeConcessions::userWith($school, Role::Principal));
    expect(fn () => app(SaveSetting::class)->handle(PlanDiscountLastDay::SETTING, '03-31'))->toThrow(AuthorizationException::class);
});

it('gives the 5% on the full year, Nu. 7,500 on Nu. 1,50,000, to a family that pays by 31 March, on a charge made two days into March', function (): void {
    ['section' => $section] = pldSchool();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeeDues::generate($pema, '2026-03-03');
    expect(pldCharge($pema))->toBe(['Nu. 150,000.00', 'Nu. 7,500.00', '2026-03-31', 'Nu. 0.00', 'Nu. 150,000.00']);

    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(142_500))], on: '2026-03-31');
    expect(pldCharge($pema))->toBe(['Nu. 150,000.00', 'Nu. 7,500.00', '2026-03-31', 'Nu. 7,500.00', 'Nu. 0.00']);
});

it('gives nothing to a family that pays the same sum on 1 April: Nu. 7,500 is still owed', function (): void {
    ['section' => $section] = pldSchool();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeeDues::generate($pema, '2026-03-03');

    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(142_500))], on: '2026-04-01');
    expect(pldCharge($pema))->toBe(['Nu. 150,000.00', 'Nu. 7,500.00', '2026-03-31', 'Nu. 0.00', 'Nu. 7,500.00']);
});

it('makes no offer to a student who joins after 31 March, and still writes it, already ended, on a year first charged in April (review I2)', function (): void {
    ['section' => $section] = pldSchool();
    $joiner = FeeEnrolments::enrol($section, 'Dawa', '2026-07-10');
    FeeDues::generate($joiner, '2026-07-10');
    $late = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($late, '2026-04-01');

    expect(pldCharge($joiner))->toBe(['Nu. 100,000.00', null, null, 'Nu. 0.00', 'Nu. 100,000.00'])
        ->and(pldCharge($late))->toBe(['Nu. 150,000.00', 'Nu. 7,500.00', '2026-03-31', 'Nu. 0.00', 'Nu. 150,000.00']);

    // Paid in full at once: still no discount for the joiner. And money received after 31 March never earns it on
    // the year charged late: Nu. 7,500 stays owed.
    FeePayments::record([new PaymentLineInput($joiner->student_id, Money::ngultrum(100_000))], on: '2026-07-10');
    FeePayments::record([new PaymentLineInput($late->student_id, Money::ngultrum(142_500))], on: '2026-04-01', ref: 'MB-1002');
    expect(pldCharge($joiner))->toBe(['Nu. 100,000.00', null, null, 'Nu. 0.00', 'Nu. 0.00'])
        ->and(pldCharge($late))->toBe(['Nu. 150,000.00', 'Nu. 7,500.00', '2026-03-31', 'Nu. 0.00', 'Nu. 7,500.00']);
});

it('gives the Nu. 7,500 to a family whose money was received by 31 March though the year was charged on 2 April (review I2)', function (): void {
    ['section' => $section] = pldSchool();
    // Paid on 20 March, before the year is charged: held as advance.
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(142_500))], on: '2026-03-20');
    expect(FeeCharge::query()->where('enrolment_id', $pema->id)->count())->toBe(0);
    FeeDues::generate($pema, '2026-04-02');
    expect(pldCharge($pema))->toBe(['Nu. 150,000.00', 'Nu. 7,500.00', '2026-03-31', 'Nu. 7,500.00', 'Nu. 0.00']);

    // The year charged on 2 April first, the transfer of 31 March entered afterwards with its received day: earned.
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-04-02');
    FeePayments::record([new PaymentLineInput($karma->student_id, Money::ngultrum(142_500))], on: '2026-03-31', ref: 'MB-1003');
    expect(pldCharge($karma))->toBe(['Nu. 150,000.00', 'Nu. 7,500.00', '2026-03-31', 'Nu. 7,500.00', 'Nu. 0.00']);
});

it('lets the last day govern a plan whose discount has no days: nothing off when charged, earned by 31 March only (review I3)', function (): void {
    ['section' => $section] = pldSchool(days: null);
    $intime = FeeEnrolments::enrol($section, 'Pema');
    $late = FeeEnrolments::enrol($section, 'Karma');
    $joiner = FeeEnrolments::enrol($section, 'Dawa', '2026-07-10');
    FeeDues::generate($intime, '2026-03-03');
    FeeDues::generate($late, '2026-03-03');
    FeeDues::generate($joiner, '2026-07-10');
    expect(pldCharge($intime))->toBe(['Nu. 150,000.00', 'Nu. 7,500.00', '2026-03-31', 'Nu. 0.00', 'Nu. 150,000.00'])
        ->and(pldCharge($joiner))->toBe(['Nu. 100,000.00', null, null, 'Nu. 0.00', 'Nu. 100,000.00']);

    FeePayments::record([new PaymentLineInput($intime->student_id, Money::ngultrum(142_500))], on: '2026-03-31');
    FeePayments::record([new PaymentLineInput($late->student_id, Money::ngultrum(142_500))], on: '2026-11-01', ref: 'MB-1004');
    expect(pldCharge($intime))->toBe(['Nu. 150,000.00', 'Nu. 7,500.00', '2026-03-31', 'Nu. 7,500.00', 'Nu. 0.00'])
        ->and(pldCharge($late))->toBe(['Nu. 150,000.00', 'Nu. 7,500.00', '2026-03-31', 'Nu. 0.00', 'Nu. 7,500.00']);
});

it('says "if paid by 31 March" on the Schedule screen for a discount with no days too, shows the year in full with what paying in time takes off, and "5%" alone with no last day', function (): void {
    pldSchool(days: null);
    Livewire::test(Schedule::class)->assertSee('5%, if paid by 31 March')
        ->assertSee('Nu. 150,000.00')->assertDontSee('Nu. 142,500.00')->assertSee('Nu. 7,500.00');

    app(SaveSetting::class)->handle(PlanDiscountLastDay::SETTING, '');
    Livewire::test(Schedule::class)->assertDontSee('if paid by')->assertSee('Nu. 142,500.00');
});

it('keeps thirty days from the day the charge is made at a school with no fixed last day', function (): void {
    ['section' => $section] = pldSchool(null);
    $joiner = FeeEnrolments::enrol($section, 'Dawa', '2026-07-10');
    FeeDues::generate($joiner, '2026-07-10');

    expect(pldCharge($joiner))->toBe(['Nu. 100,000.00', 'Nu. 5,000.00', '2026-08-09', 'Nu. 0.00', 'Nu. 100,000.00']);
});

it('sets and clears the last day on the Calendar screen, and the Schedule screen then says "if paid by 31 March"', function (): void {
    pldSchool(null);
    Livewire::test(Schedule::class)->assertSee('5%, if paid within 30 days')->assertDontSee('if paid by');

    $screen = Livewire::test(Calendar::class)
        ->assertSee(__('fees.calendar.last_day.title'))
        ->assertSet('lastDayMonth', '')->assertSet('lastDayDay', '')
        ->set('lastDayMonth', '03')->set('lastDayDay', '31')
        ->call('saveLastDay')
        ->assertSee(__('fees.calendar.last_day.saved'));
    $screen->assertHasNoErrors();
    expect(PlanDiscountLastDay::stored())->toBe('03-31');
    Livewire::test(Schedule::class)->assertSee('5%, if paid by 31 March')->assertDontSee('if paid within 30 days');
    Livewire::test(Calendar::class)->assertSee('This day applies to all plans that have a discount.');

    // A day the month does not have, or no day, is refused under the day; a single digit is taken.
    foreach (['31' => '04', '' => '04', 'x' => '04'] as $day => $month) {
        Livewire::test(Calendar::class)->assertSet('lastDayMonth', '03')->assertSet('lastDayDay', '31')
            ->set('lastDayMonth', $month)->set('lastDayDay', (string) $day)->call('saveLastDay')->assertHasErrors(['lastDayDay']);
    }
    expect(PlanDiscountLastDay::stored())->toBe('03-31');
    Livewire::test(Calendar::class)->set('lastDayMonth', '04')->set('lastDayDay', '5')->call('saveLastDay')->assertHasNoErrors();
    expect(PlanDiscountLastDay::stored())->toBe('04-05');

    // No month: no fixed last day.
    $cleared = Livewire::test(Calendar::class)->assertSet('lastDayDay', '5')->set('lastDayMonth', '')->call('saveLastDay')->assertSet('lastDayDay', '');
    $cleared->assertHasNoErrors();
    expect(PlanDiscountLastDay::stored())->toBeNull();
});
