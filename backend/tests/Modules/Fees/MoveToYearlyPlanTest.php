<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\CancelCharge;
use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\SaveInstalment;
use App\Modules\Fees\Actions\SetFeePlan;
use App\Modules\Fees\Actions\SetPlanForMany;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Livewire\FeeSetup;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\Support\PlanDiscountLastDay;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use LogicException;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;

/*
 * A family on the four instalments that pays the whole year by the school's last day (accountant answers round 2,
 * review I1): the pilot charges everyone the first instalment on 3 March, and the parent then pays the year in March.
 * Moved to the yearly plan while the instalments charged are unpaid, the instalments are cancelled and the year is
 * charged whole, with the 5% to earn until 31 March. The pilot's prices: Nu. 12,500 a month, Nu. 1,50,000 a year.
 */

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * FeeDues' school on $today with the pilot's schedule from March 2026 (the yearly plan 5% within 30 days), the four
 * instalments the default plan, and $lastDay the school's fixed last day (null: none).
 *
 * @return array{school: School, section: Section, accountant: User}
 */
function mtySchool(string $today = '2026-03-05', ?string $lastDay = '03-31'): array
{
    Carbon::setTestNow('2026-11-15 10:00:00');
    $fixture = FeeDues::school(publish: false);
    $draft = FeeScheduleVersion::query()->where('academic_year_id', $fixture['year']->id)->with('terms')->sole();
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'),
        [['head_id' => FeeDues::head('TUI')->id, 'class_id' => null, 'amount' => Money::ngultrum(12_500)]],
        [...$draft->rates(), 'annual' => '0.05'], ['annual' => 30]);
    app(SaveSetting::class)->handle('fees.default_plan', 'quarterly');
    if ($lastDay !== null) {
        app(SaveSetting::class)->handle(PlanDiscountLastDay::SETTING, $lastDay);
    }
    Carbon::setTestNow($today.' 10:00:00');

    return ['school' => $fixture['school'], 'section' => $fixture['section'], 'accountant' => $fixture['accountant']];
}

/**
 * $enrolment's tuition charges in the order made, each as [covers, amount, made in place of cancelled ones, the offer,
 * its last day, cancelled, conceded, discount given, still owed].
 *
 * @return list<array{string, string, bool, string|null, string|null, string, string, string, string}>
 */
function mtyCharges(Enrolment $enrolment): array
{
    return array_values(FeeCharge::query()->where('enrolment_id', $enrolment->id)->orderBy('id')->get()->map(function (FeeCharge $charge): array {
        $inForce = fn (AdjustmentKind $kind): string => Money::sum(Outstanding::inForce()->where('fee_charge_adjustments.fee_charge_id', $charge->id)->where('fee_charge_adjustments.kind', $kind)->get()
            ->map(fn (FeeChargeAdjustment $a): Money => $a->amount)->all())->format();

        return [$charge->covers_from?->toDateString().'..'.$charge->covers_to?->toDateString(), $charge->amount->format(), $charge->replaces_cancelled,
            $charge->plan_discount_amount?->format(), $charge->plan_discount_by?->toDateString(),
            $inForce(AdjustmentKind::Cancellation), $inForce(AdjustmentKind::Concession), $inForce(AdjustmentKind::PlanDiscount), Outstanding::ofCharge($charge)->format()];
    })->all());
}

/** What the books hold for $enrolment's student on Fees receivable, debits less credits. */
function mtyReceivable(Enrolment $enrolment): string
{
    $row = dbRow("select coalesce(sum(l.debit_amount - l.credit_amount), 0)::text as owed from journal_lines l join ledger_accounts a on a.id = l.account_id
        join ledger_account_mappings m on m.account_id = a.id where m.mapping_key = 'fees.receivable' and l.party_id = ?", [$enrolment->student_id]);

    return Money::chhetrum((int) (is_string($row['owed']) ? $row['owed'] : throw new LogicException('owed')))->format();
}

/** @return list<array{string, string}> the fee enrolment's plan rows as [from, plan] */
function mtyPlans(Enrolment $enrolment): array
{
    return FeeEnrolments::plans(FeeEnrolment::query()->where('enrolment_id', $enrolment->id)->sole());
}

it('cancels the unpaid first instalment and charges the year whole when a family is moved to the yearly plan in March, and the Nu. 7,500 is then earned by 31 March', function (): void {
    ['section' => $section] = mtySchool();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeeDues::generate($pema, '2026-03-03');
    expect(mtyCharges($pema))->toBe([['2026-03-01..2026-05-31', 'Nu. 37,500.00', false, null, null, 'Nu. 0.00', 'Nu. 0.00', 'Nu. 0.00', 'Nu. 37,500.00']])
        ->and(mtyReceivable($pema))->toBe('Nu. 37,500.00');

    app(SetPlanForMany::class)->handle([$pema->id], FeePlan::Annual, CarbonImmutable::parse('2026-03-01'));

    expect(mtyCharges($pema))->toBe([
        ['2026-03-01..2026-05-31', 'Nu. 37,500.00', false, null, null, 'Nu. 37,500.00', 'Nu. 0.00', 'Nu. 0.00', 'Nu. 0.00'],
        ['2026-03-01..2027-02-28', 'Nu. 150,000.00', true, 'Nu. 7,500.00', '2026-03-31', 'Nu. 0.00', 'Nu. 0.00', 'Nu. 0.00', 'Nu. 150,000.00'],
    ])
        // Nothing counted twice: the books hold the year once for the student.
        ->and(mtyReceivable($pema))->toBe('Nu. 150,000.00')
        ->and(mtyPlans($pema))->toBe([['2026-03-01', 'annual']])
        ->and(FeeAdjustmentRequest::query()->count())->toBe(0);
    $year = FeeCharge::query()->where('enrolment_id', $pema->id)->where('replaces_cancelled', true)->sole();
    expect([$year->issued_on->toDateString(), $year->months])->toBe(['2026-03-05', 12])
        ->and(FeeChargeAdjustment::query()->where('kind', AdjustmentKind::Cancellation)->sole()->reason)->toBe(__('fees.enrolment.yearly_reason'));

    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(142_500))], on: '2026-03-05');
    expect(mtyCharges($pema)[1])->toBe(['2026-03-01..2027-02-28', 'Nu. 150,000.00', true, 'Nu. 7,500.00', '2026-03-31', 'Nu. 0.00', 'Nu. 0.00', 'Nu. 7,500.00', 'Nu. 0.00'])
        ->and(mtyReceivable($pema))->toBe('Nu. 0.00');

    // Charged whole on the yearly plan, the year stays yearly (R270), and a second move changes nothing.
    expect(refusedWith(fn () => app(SetFeePlan::class)->handle($pema, FeePlan::Quarterly, CarbonImmutable::parse('2026-06-01'))))->toBe('from_month|fees.enrolment.month_charged')
        ->and(refusedWith(fn () => app(SetFeePlan::class)->handle($pema, FeePlan::Annual, CarbonImmutable::parse('2026-03-01'))))->toBe('from_month|fees.enrolment.month_charged')
        ->and(FeeCharge::query()->count())->toBe(2);
});

it('does the same for one student through SetFeePlan, and a month before the first billed one is taken as the first', function (): void {
    ['section' => $section] = mtySchool();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeeDues::generate($pema, '2026-03-03');

    app(SetFeePlan::class)->handle($pema, FeePlan::Annual, CarbonImmutable::parse('2026-01-01'));

    expect(array_column(mtyCharges($pema), 8))->toBe(['Nu. 0.00', 'Nu. 150,000.00'])
        ->and(mtyReceivable($pema))->toBe('Nu. 150,000.00')
        ->and(mtyPlans($pema))->toBe([['2026-03-01', 'annual']]);
});

it('keeps the sibling discount right: reversed on the cancelled instalment, written afresh on the year, and the 5% still on the full fee', function (): void {
    ['school' => $school, 'section' => $section, 'accountant' => $accountant] = mtySchool();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeeEnrolments::ensure($pema);
    FeeConcessions::approve($school, FeeConcessions::propose($pema, '0.10'), FeeConcessions::userWith($school, Role::Principal), $accountant);
    FeeDues::generate($pema, '2026-03-03');
    expect(mtyCharges($pema))->toBe([['2026-03-01..2026-05-31', 'Nu. 37,500.00', false, null, null, 'Nu. 0.00', 'Nu. 3,750.00', 'Nu. 0.00', 'Nu. 33,750.00']]);

    app(SetPlanForMany::class)->handle([$pema->id], FeePlan::Annual, CarbonImmutable::parse('2026-03-01'));

    expect(mtyCharges($pema))->toBe([
        ['2026-03-01..2026-05-31', 'Nu. 37,500.00', false, null, null, 'Nu. 37,500.00', 'Nu. 0.00', 'Nu. 0.00', 'Nu. 0.00'],
        ['2026-03-01..2027-02-28', 'Nu. 150,000.00', true, 'Nu. 7,500.00', '2026-03-31', 'Nu. 0.00', 'Nu. 15,000.00', 'Nu. 0.00', 'Nu. 135,000.00'],
    ])->and(mtyReceivable($pema))->toBe('Nu. 135,000.00');

    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(127_500))], on: '2026-03-05');
    expect(mtyCharges($pema)[1][7])->toBe('Nu. 7,500.00')
        ->and(mtyCharges($pema)[1][8])->toBe('Nu. 0.00')
        ->and(mtyReceivable($pema))->toBe('Nu. 0.00');
});

it('refuses the move, saying why, while an instalment has money, a cancellation or a waiting request on it, and changes nothing', function (): void {
    ['section' => $section] = mtySchool();
    $paid = FeeEnrolments::enrol($section, 'Pema');
    $cut = FeeEnrolments::enrol($section, 'Karma');
    $clean = FeeEnrolments::enrol($section, 'Dawa');
    foreach ([$paid, $cut, $clean] as $enrolment) {
        FeeDues::generate($enrolment, '2026-03-03');
    }
    FeePayments::record([new PaymentLineInput($paid->student_id, Money::ngultrum(1_000))], on: '2026-03-04');
    app(CancelCharge::class)->handle(FeeCharge::query()->where('enrolment_id', $cut->id)->sole(), Money::ngultrum(500), null, 'A day away');

    $move = fn (Enrolment $enrolment): ?string => refusedWith(fn () => app(SetFeePlan::class)->handle($enrolment, FeePlan::Annual, CarbonImmutable::parse('2026-03-01')));
    expect($move($paid))->toBe('from_month|fees.enrolment.yearly_needs_unpaid')
        ->and($move($cut))->toBe('from_month|fees.enrolment.yearly_needs_unpaid')
        ->and(__('fees.enrolment.yearly_needs_unpaid'))->toContain('void that payment, change the plan, then record the payment again');

    // In a batch the refusal names the student, and nobody in it is moved.
    expect(refusalMessage(fn () => app(SetPlanForMany::class)->handle([$clean->id, $paid->id], FeePlan::Annual, CarbonImmutable::parse('2026-03-01'))))
        ->toStartWith('Pema ')->toContain('so the plan cannot change to yearly')
        ->and(refusedWith(fn () => app(SetPlanForMany::class)->handle([$clean->id, $paid->id], FeePlan::Annual, CarbonImmutable::parse('2026-03-01'))))->toBe('from_month|fees.setup.yearly_needs_unpaid_for')
        ->and(FeeCharge::query()->count())->toBe(3)
        ->and(mtyPlans($clean))->toBe([['2026-03-01', 'quarterly']])
        ->and(mtyPlans($paid))->toBe([['2026-03-01', 'quarterly']])
        ->and(mtyReceivable($clean))->toBe('Nu. 37,500.00');

    // A request waiting with the principal (a cancellation asked after the charge's issue month) refuses it too.
    Carbon::setTestNow('2026-04-02 10:00:00');
    $asked = app(CancelCharge::class)->handle(FeeCharge::query()->where('enrolment_id', $clean->id)->sole(), null, null, 'Asked in April');
    expect($asked)->toBeInstanceOf(FeeAdjustmentRequest::class)
        ->and($move($clean))->toBe('from_month|fees.enrolment.yearly_needs_unpaid');
});

it('moves a family after the last day too while every instalment charged is unpaid: the offer is written already ended, and only money received by 31 March earns it (review I2)', function (): void {
    ['section' => $section] = mtySchool('2026-04-05');
    $intime = FeeEnrolments::enrol($section, 'Pema');
    $late = FeeEnrolments::enrol($section, 'Karma');
    foreach ([$intime, $late] as $enrolment) {
        FeeDues::generate($enrolment, '2026-03-03');
    }
    app(SetPlanForMany::class)->handle([$intime->id, $late->id], FeePlan::Annual, CarbonImmutable::parse('2026-03-01'));

    foreach ([$intime, $late] as $enrolment) {
        expect(mtyCharges($enrolment))->toBe([
            ['2026-03-01..2026-05-31', 'Nu. 37,500.00', false, null, null, 'Nu. 37,500.00', 'Nu. 0.00', 'Nu. 0.00', 'Nu. 0.00'],
            ['2026-03-01..2027-02-28', 'Nu. 150,000.00', true, 'Nu. 7,500.00', '2026-03-31', 'Nu. 0.00', 'Nu. 0.00', 'Nu. 0.00', 'Nu. 150,000.00'],
        ]);
    }
    // No request to the principal, though April is past the instalment's issue month: the months are charged again at once.
    expect(FeeAdjustmentRequest::query()->count())->toBe(0);

    // The transfer of 30 March entered now with its received day earns it; money received on 2 April does not.
    FeePayments::record([new PaymentLineInput($intime->student_id, Money::ngultrum(142_500))], on: '2026-03-30');
    FeePayments::record([new PaymentLineInput($late->student_id, Money::ngultrum(142_500))], on: '2026-04-02', ref: 'MB-1002');
    expect([mtyCharges($intime)[1][7], mtyCharges($intime)[1][8]])->toBe(['Nu. 7,500.00', 'Nu. 0.00'])
        ->and([mtyCharges($late)[1][7], mtyCharges($late)[1][8]])->toBe(['Nu. 0.00', 'Nu. 7,500.00']);
});

it('cancels every instalment charged and makes a later plan row yearly too, so the year is whole', function (): void {
    ['section' => $section] = mtySchool('2026-06-02');
    $pema = FeeEnrolments::enrol($section, 'Pema');
    app(SetFeePlan::class)->handle($pema, FeePlan::Monthly, CarbonImmutable::parse('2026-12-01'));
    FeeDues::generate($pema, '2026-06-02');
    expect(array_column(mtyCharges($pema), 0))->toBe(['2026-03-01..2026-05-31', '2026-06-01..2026-08-31'])
        ->and(mtyPlans($pema))->toBe([['2026-03-01', 'quarterly'], ['2026-12-01', 'monthly']]);

    // From June the year would not be whole (March to May stays an instalment): the plan change's own refusal.
    expect(refusedWith(fn () => app(SetFeePlan::class)->handle($pema, FeePlan::Annual, CarbonImmutable::parse('2026-06-01'))))->toBe('from_month|fees.enrolment.month_charged');

    app(SetFeePlan::class)->handle($pema, FeePlan::Annual, CarbonImmutable::parse('2026-03-01'));
    expect(mtyCharges($pema))->toBe([
        ['2026-03-01..2026-05-31', 'Nu. 37,500.00', false, null, null, 'Nu. 37,500.00', 'Nu. 0.00', 'Nu. 0.00', 'Nu. 0.00'],
        ['2026-06-01..2026-08-31', 'Nu. 37,500.00', false, null, null, 'Nu. 37,500.00', 'Nu. 0.00', 'Nu. 0.00', 'Nu. 0.00'],
        ['2026-03-01..2027-02-28', 'Nu. 150,000.00', true, 'Nu. 7,500.00', '2026-03-31', 'Nu. 0.00', 'Nu. 0.00', 'Nu. 0.00', 'Nu. 150,000.00'],
    ])
        ->and(mtyPlans($pema))->toBe([['2026-03-01', 'annual'], ['2026-12-01', 'annual']])
        ->and(mtyReceivable($pema))->toBe('Nu. 150,000.00');
});

it('keeps the old refusal at a school with no fixed last day, and for any plan but the yearly one', function (): void {
    ['section' => $section] = mtySchool(lastDay: null);
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeeDues::generate($pema, '2026-03-03');
    expect(refusedWith(fn () => app(SetFeePlan::class)->handle($pema, FeePlan::Annual, CarbonImmutable::parse('2026-03-01'))))->toBe('from_month|fees.enrolment.month_charged')
        ->and(refusedWith(fn () => app(SetPlanForMany::class)->handle([$pema->id], FeePlan::Annual, CarbonImmutable::parse('2026-03-01'))))->toBe('from_month|fees.setup.month_charged_for');

    app(SaveSetting::class)->handle(PlanDiscountLastDay::SETTING, '03-31');
    expect(refusedWith(fn () => app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'))))->toBe('from_month|fees.enrolment.month_charged')
        ->and(refusedWith(fn () => app(SetPlanForMany::class)->handle([$pema->id], FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'))))->toBe('from_month|fees.setup.month_charged_for')
        ->and(mtyCharges($pema))->toBe([['2026-03-01..2026-05-31', 'Nu. 37,500.00', false, null, null, 'Nu. 0.00', 'Nu. 0.00', 'Nu. 0.00', 'Nu. 37,500.00']]);

    // A month not yet charged still changes the plan the old way, to yearly too: nothing is cancelled.
    app(SetFeePlan::class)->handle($pema, FeePlan::Annual, CarbonImmutable::parse('2026-06-01'));
    expect(array_column(mtyCharges($pema), 5))->toBe(['Nu. 0.00', 'Nu. 0.00'])
        ->and(array_column(mtyCharges($pema), 2))->toBe([false, false])
        ->and(mtyPlans($pema))->toBe([['2026-03-01', 'quarterly'], ['2026-06-01', 'annual']]);
});

it('changes nothing when the year cannot be charged today: the yearly instalment\'s issue day has not come', function (): void {
    ['section' => $section, 'school' => $school] = mtySchool();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeeDues::generate($pema, '2026-03-03');
    $annual = FeePlanInstalment::query()->where('plan', FeePlan::Annual)->sole();
    app(SaveInstalment::class)->handle($annual, CarbonImmutable::parse('2026-03-20'), CarbonImmutable::parse('2026-03-31'));

    expect(refusedWith(fn () => app(SetFeePlan::class)->handle($pema, FeePlan::Annual, CarbonImmutable::parse('2026-03-01'))))->toBe('from_month|fees.enrolment.yearly_not_charged')
        ->and(refusedWith(fn () => app(SetPlanForMany::class)->handle([$pema->id], FeePlan::Annual, CarbonImmutable::parse('2026-03-01'))))->toBe('from_month|fees.setup.yearly_not_charged_for')
        ->and(refusalMessage(fn () => app(SetPlanForMany::class)->handle([$pema->id], FeePlan::Annual, CarbonImmutable::parse('2026-03-01'))))->toStartWith('Pema ')
        ->and(mtyCharges($pema))->toBe([['2026-03-01..2026-05-31', 'Nu. 37,500.00', false, null, null, 'Nu. 0.00', 'Nu. 0.00', 'Nu. 0.00', 'Nu. 37,500.00']])
        ->and(mtyPlans($pema))->toBe([['2026-03-01', 'quarterly']])
        ->and(mtyReceivable($pema))->toBe('Nu. 37,500.00');
});

it('says on the fee setup screen that a family paying the whole year by the last day is moved to the yearly plan first, only at a school with a last day', function (): void {
    ['section' => $section] = mtySchool();
    FeeEnrolments::enrol($section, 'Pema');
    Livewire::test(FeeSetup::class)->assertSee('paying the whole year by 31 March');

    // The form moves a charged student, and shows the refusal for one with money on the instalment.
    $pema = Enrolment::query()->sole();
    FeeDues::generate($pema, '2026-03-03');
    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(1_000))], on: '2026-03-04');
    $refused = Livewire::test(FeeSetup::class)->set('selected', [$pema->id])->set('plan', 'annual')->set('fromMonth', '2026-03-01')->call('setPlan');
    $refused->assertHasErrors(['fromMonth']);
    $refused->assertSee('so the plan cannot change to yearly');
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-03-03');
    $moved = Livewire::test(FeeSetup::class)->set('selected', [$karma->id])->set('plan', 'annual')->set('fromMonth', '2026-03-01')->call('setPlan');
    $moved->assertHasNoErrors();
    expect(array_column(mtyCharges($karma), 1))->toBe(['Nu. 37,500.00', 'Nu. 150,000.00']);

    app(SaveSetting::class)->handle(PlanDiscountLastDay::SETTING, '');
    Livewire::test(FeeSetup::class)->assertDontSee('paying the whole year by');
});
