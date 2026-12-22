<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\AssignFeeHead;
use App\Modules\Fees\Actions\GenerateDues;
use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\Input\RecordDepositInput;
use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\RecordDeposit;
use App\Modules\Fees\Actions\SaveFeeHead;
use App\Modules\Fees\Actions\SettleLeaver;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\Calculation\LeaverCancellation;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\LeaverChargedThrough;
use App\Modules\Fees\Livewire\Approvals\DepositReleases as DepositReleaseApprovals;
use App\Modules\Fees\Livewire\Calendar;
use App\Modules\Fees\Livewire\NeedsAttention\Leavers;
use App\Modules\Fees\Livewire\StudentFees;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Queries\DuesContext;
use App\Modules\Fees\Queries\LeaverCharges;
use App\Modules\Fees\Queries\NeedsAttention;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\DepositReleases;
use Tests\Support\FeeCancellations;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;

/*
 * A leaver charged through the half-year they leave in (pilot plan F3.1; spec 7; R34, R35; Review Focus 5). The
 * pilot's prices: tuition Nu. 12,500 a month, so a year is Nu. 1,50,000, a half-year Nu. 75,000 and a quarter
 * Nu. 37,500. The year's fee months run March 2026 to February 2027; the half-years are March to August and
 * September to February. No plan discount in this school unless a test says so.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * FeeDues' school with tuition at Nu. 12,500 a month from March 2026 (and, with $boarding, hostel at Nu. 3,000, mess
 * at Nu. 2,000 and a transport head of the school's own at Nu. 1,500), $plan the default plan, $rates the plan
 * discounts (none by default), a principal; the accountant signed in.
 *
 * @param  array<string, string>  $rates
 * @param  array<string, int>  $days
 * @return array{school: School, accountant: User, principal: User, year: AcademicYear, section: Section}
 */
function lctSchool(string $plan = 'annual', bool $boarding = false, array $rates = [], array $days = []): array
{
    $fixture = FeeDues::school(publish: false);
    $draft = FeeScheduleVersion::query()->where('academic_year_id', $fixture['year']->id)->with('terms')->sole();
    $lines = [['head_id' => FeeDues::head('TUI')->id, 'class_id' => null, 'amount' => Money::ngultrum(12_500)]];
    if ($boarding) {
        $hostel = FeeDues::head('HOS');
        app(SaveFeeHead::class)->handle(['code' => 'TRN', 'name' => 'Transport', 'basis' => 'plan', 'applies_to' => 'selected',
            'income_account_id' => $hostel->income_account_id, 'concession_account_id' => $hostel->concession_account_id]);
        foreach (['HOS' => 3_000, 'MES' => 2_000, 'TRN' => 1_500] as $code => $ngultrum) {
            $lines[] = ['head_id' => FeeDues::head($code)->id, 'class_id' => null, 'amount' => Money::ngultrum($ngultrum)];
        }
    }
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'), $lines, [...$draft->rates(), ...$rates], $days);
    app(SaveSetting::class)->handle('fees.default_plan', $plan);
    $principal = FeeConcessions::userWith($fixture['school'], Role::Principal);
    ActsInSchool::signedIn($fixture['school'], $fixture['accountant']);

    return [...$fixture, 'principal' => $principal];
}

/** $enrolment's student leaves on $on (SaveStudent: the enrolment closes, status left); its fee enrolment. */
function lctLeave(Enrolment $enrolment, string $on): FeeEnrolment
{
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => $on], Student::query()->findOrFail($enrolment->student_id));

    return FeeEnrolments::ensure($enrolment->refresh());
}

function lctHalfYear(): void
{
    app(SaveSetting::class)->handle(LeaverChargedThrough::SETTING, LeaverChargedThrough::HalfYear->value);
}

/**
 * $enrolment's charges as [head code, first month, last month, amount], in month order.
 *
 * @return list<array{string, string, string, string}>
 */
function lctRows(Enrolment $enrolment): array
{
    return array_values(FeeCharge::query()->where('enrolment_id', $enrolment->id)->with('head')->orderBy('covers_from')->orderBy('fee_head_id')->get()
        ->map(fn (FeeCharge $charge): array => [$charge->head->code, (string) $charge->covers_from?->toDateString(), (string) $charge->covers_to?->toDateString(), $charge->amount->format()])->all());
}

/**
 * The cancellations on $enrolment's charges as [amount, months from, leaving from, left on].
 *
 * @return list<array{string, string|null, string|null, string|null}>
 */
function lctCancelled(Enrolment $enrolment): array
{
    return array_values(FeeChargeAdjustment::query()->where('kind', AdjustmentKind::Cancellation)
        ->whereIn('fee_charge_id', FeeCharge::query()->where('enrolment_id', $enrolment->id)->select('id'))->orderBy('leaving_from')->get()
        ->map(fn (FeeChargeAdjustment $a): array => [$a->amount->format(), $a->months_from?->toDateString(), $a->leaving_from?->toDateString(), $a->left_on?->toDateString()])->all());
}

function lctTuition(Enrolment $enrolment): FeeCharge
{
    return FeeCharge::query()->where('enrolment_id', $enrolment->id)->where('fee_head_id', FeeDues::head('TUI')->id)->orderBy('covers_from')->firstOrFail();
}

function lctSettle(FeeEnrolment $fe, string $reason = 'Left the school'): int
{
    return app(SettleLeaver::class)->handle($fe, $reason);
}

/**
 * $fe settled, and each request it wrote approved by the principal (the charges were issued in an earlier month).
 *
 * @param  array{school: School, principal: User, accountant: User}  $fixture
 */
function lctSettleApproved(array $fixture, FeeEnrolment $fe): int
{
    $made = lctSettle($fe);
    foreach (FeeAdjustmentRequest::query()->where('status', AdjustmentRequestStatus::Submitted)->orderBy('id')->get() as $request) {
        FeeCancellations::approve($fixture['school'], $request, $fixture['principal'], $fixture['accountant']);
    }

    return $made;
}

it('changes nothing while fees.leaver.charged_through is month', function (): void {
    $fixture = lctSchool();
    $section = $fixture['section'];
    expect(app(Settings::class)->string(LeaverChargedThrough::SETTING))->toBe('month');

    // An annual payer, the year charged, nothing paid, leaves on 14 April: May to February go, by month (D22).
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    $fe = lctLeave($pema, '2026-04-14');
    expect(LeaverCharges::chargedThrough($pema->refresh())?->toDateString())->toBe('2026-04-14')
        ->and(lctSettleApproved($fixture, $fe))->toBe(1)
        ->and(lctCancelled($pema))->toBe([['Nu. 125,000.00', '2026-05-01', '2026-05-01', '2026-04-14']])
        ->and(Outstanding::ofCharge(lctTuition($pema))->format())->toBe('Nu. 25,000.00');

    // A monthly payer who left on 14 April is billed March and April only.
    app(SaveSetting::class)->handle('fees.default_plan', 'monthly');
    $karma = FeeEnrolments::enrol($section, 'Karma');
    lctLeave($karma, '2026-04-14');
    FeeDues::generate($karma, '2026-11-15');
    expect(lctRows($karma))->toBe([
        ['TUI', '2026-03-01', '2026-03-31', 'Nu. 12,500.00'],
        ['TUI', '2026-04-01', '2026-04-30', 'Nu. 12,500.00'],
    ]);
});

it('settles an annual payer who left on 14 April having paid nothing, the annual charge at the full Nu. 1,50,000 (no plan discount in this school): September to February, Nu. 75,000, is cancelled and Nu. 75,000 stays owed', function (): void {
    $fixture = lctSchool();
    lctHalfYear();
    $pema = FeeEnrolments::enrol($fixture['section'], 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    $charge = lctTuition($pema);
    expect($charge->amount->format())->toBe('Nu. 150,000.00');

    $fe = lctLeave($pema, '2026-04-14');
    expect(LeaverCharges::chargedThrough($pema->refresh())?->toDateString())->toBe('2026-08-31')
        ->and(lctSettleApproved($fixture, $fe))->toBe(1)
        ->and(lctCancelled($pema))->toBe([['Nu. 75,000.00', '2026-09-01', '2026-09-01', '2026-04-14']])
        ->and(Outstanding::ofCharge($charge)->format())->toBe('Nu. 75,000.00')
        // Settled: nothing more to do, and off the worklist.
        ->and(lctSettle($fe))->toBe(0)
        ->and(NeedsAttention::leavers())->toBe([]);
});

it('cancels nothing for an annual payer who left on 10 October', function (): void {
    ['section' => $section] = lctSchool();
    lctHalfYear();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    $fe = lctLeave($pema, '2026-10-10');

    // Charged through 28 February 2027, the charge's last month: nothing after it to cancel, and nobody listed.
    expect(LeaverCharges::chargedThrough($pema->refresh())?->toDateString())->toBe('2027-02-28')
        ->and(LeaverCharges::toSettle($pema)->count())->toBe(0)
        ->and(NeedsAttention::leavers())->toBe([])
        ->and(lctSettle($fe))->toBe(0)
        ->and(lctCancelled($pema))->toBe([])
        ->and(Outstanding::ofCharge(lctTuition($pema))->format())->toBe('Nu. 150,000.00')
        ->and(AuditEvent::query()->where('action', SettleLeaver::AUDIT)->count())->toBe(0);
});

it('still issues May, June, July and August to a monthly payer who left on 14 April, Nu. 12,500 each, and nothing from September', function (): void {
    ['section' => $section] = lctSchool('monthly');
    lctHalfYear();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    lctLeave($pema, '2026-04-14');

    // The nightly job's shortcut finds the months owed as well (Review Focus 5): generation reads the charged-through
    // day, not the leaving day.
    $pending = GenerateDues::pendingAmong(Enrolment::query()->whereKey($pema->id)->with('academicYear')->get(), CarbonImmutable::parse('2026-11-15'), new DuesContext);
    expect($pending['pending'])->toBe([$pema->id]);
    FeeDues::generate($pema, '2026-11-15');

    expect(lctRows($pema))->toBe([
        ['TUI', '2026-03-01', '2026-03-31', 'Nu. 12,500.00'],
        ['TUI', '2026-04-01', '2026-04-30', 'Nu. 12,500.00'],
        ['TUI', '2026-05-01', '2026-05-31', 'Nu. 12,500.00'],
        ['TUI', '2026-06-01', '2026-06-30', 'Nu. 12,500.00'],
        ['TUI', '2026-07-01', '2026-07-31', 'Nu. 12,500.00'],
        ['TUI', '2026-08-01', '2026-08-31', 'Nu. 12,500.00'],
    ])
        // Generated through August: nothing more is pending, and there is nothing to settle.
        ->and(GenerateDues::pendingAmong(Enrolment::query()->whereKey($pema->id)->with('academicYear')->get(), CarbonImmutable::parse('2026-11-15'), new DuesContext)['pending'])->toBe([])
        ->and(NeedsAttention::leavers())->toBe([]);
});

it('bills a leaver\'s hostel and transport heads through August as well: the rule bounds every plan head, not tuition alone', function (): void {
    ['section' => $section] = lctSchool('monthly', boarding: true);
    lctHalfYear();
    // Enrolled and given hostel and transport in March (each save generates to that day), left on 14 April.
    Carbon::setTestNow('2026-03-02 10:00:00');
    $pema = FeeEnrolments::enrol($section, 'Pema');
    foreach (['HOS', 'TRN'] as $code) {
        app(AssignFeeHead::class)->handle($pema, FeeDues::head($code), CarbonImmutable::parse('2026-03-01'));
    }
    Carbon::setTestNow('2026-11-15 10:00:00');
    lctLeave($pema, '2026-04-14');
    FeeDues::generate($pema, '2026-11-15');

    $rows = lctRows($pema);
    foreach (['TUI' => 'Nu. 12,500.00', 'HOS' => 'Nu. 3,000.00', 'TRN' => 'Nu. 1,500.00'] as $code => $amount) {
        $theirs = array_values(array_filter($rows, fn (array $row): bool => $row[0] === $code));
        expect(array_map(fn (array $row): string => $row[1], $theirs))->toBe(['2026-03-01', '2026-04-01', '2026-05-01', '2026-06-01', '2026-07-01', '2026-08-01'])
            ->and(array_unique(array_map(fn (array $row): string => $row[3], $theirs)))->toBe([$amount]);
    }
    // Mess was not assigned: never billed.
    expect(count($rows))->toBe(18);
});

it('issues the June to August quarter to a quarterly payer who left in April, and neither of the later two', function (): void {
    ['section' => $section] = lctSchool('quarterly');
    lctHalfYear();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    lctLeave($pema, '2026-04-14');
    FeeDues::generate($pema, '2026-11-15');

    expect(lctRows($pema))->toBe([
        ['TUI', '2026-03-01', '2026-05-31', 'Nu. 37,500.00'],
        ['TUI', '2026-06-01', '2026-08-31', 'Nu. 37,500.00'],
    ]);
});

it('never issues the second half-yearly instalment to a leaver of April, and cancels it whole if it was already issued and unpaid', function (): void {
    $fixture = lctSchool('half_yearly');
    $section = $fixture['section'];
    lctHalfYear();
    // Left before the second half was issued: never issued.
    $pema = FeeEnrolments::enrol($section, 'Pema');
    lctLeave($pema, '2026-04-14');
    FeeDues::generate($pema, '2026-11-15');
    expect(lctRows($pema))->toBe([['TUI', '2026-03-01', '2026-08-31', 'Nu. 75,000.00']]);

    // Both halves issued while still in the school, the leaving (on 14 April) recorded later: the first half stays
    // whole, the second is cancelled whole, by month.
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-11-15');
    expect(count(lctRows($karma)))->toBe(2);
    $fe = lctLeave($karma, '2026-04-14');
    expect(lctSettleApproved($fixture, $fe))->toBe(1)
        ->and(lctCancelled($karma))->toBe([['Nu. 75,000.00', '2026-09-01', '2026-09-01', '2026-04-14']])
        ->and(Outstanding::ofCharge(lctTuition($karma))->format())->toBe('Nu. 75,000.00');
});

it('moves nothing that was paid: an annual payer who paid in full and left in April gets no cancellation', function (): void {
    ['section' => $section] = lctSchool();
    lctHalfYear();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    FeePayments::record([[$pema->student_id, 150_000]]);
    $fe = lctLeave($pema, '2026-04-14');

    expect(NeedsAttention::leavers())->toBe([])
        ->and(lctSettle($fe))->toBe(0)
        ->and(FeeAdjustmentRequest::query()->count())->toBe(0)
        ->and(lctCancelled($pema))->toBe([])
        ->and(Outstanding::ofCharge(lctTuition($pema))->format())->toBe('Nu. 0.00')
        ->and(Outstanding::advancePerStudent())->toBe([]);
});

it('keeps the plan discount of an annual payer who paid in time and left in the first half: nothing is cancelled, nothing taken back, nothing refunded (R198)', function (): void {
    // The pilot's annual 5% within 30 days: the year issued on 1 March is Nu. 1,50,000, Nu. 1,42,500 by 31 March.
    ['section' => $section] = lctSchool(rates: ['annual' => '0.05'], days: ['annual' => 30]);
    lctHalfYear();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(142_500))], on: '2026-03-20');
    $charge = lctTuition($pema);
    $discounts = fn (): array => FeeChargeAdjustment::query()->where('fee_charge_id', $charge->id)->where('kind', AdjustmentKind::PlanDiscount)->get()
        ->map(fn (FeeChargeAdjustment $a): array => [$a->amount->format(), $a->reverses_adjustment_id === null])->all();
    expect($discounts())->toBe([['Nu. 7,500.00', true]]);

    // Leaves on 14 April, charged through 31 August (Nu. 75,000 of months kept, far under the Nu. 1,42,500 paid).
    // Nothing paid moves (D22), and what is left beyond it is the discount: nothing is owed, so nothing is cancelled
    // and the 5% stays. The family gets nothing back for September to February.
    $fe = lctLeave($pema, '2026-04-14');
    expect(LeaverCharges::plan($pema->refresh()))->toBe([])
        ->and(NeedsAttention::leavers())->toBe([])
        ->and(lctSettle($fe))->toBe(0)
        ->and(FeeAdjustmentRequest::query()->count())->toBe(0)
        ->and($discounts())->toBe([['Nu. 7,500.00', true]])
        ->and(Outstanding::ofCharge($charge)->format())->toBe('Nu. 0.00')
        ->and(Outstanding::advancePerStudent())->toBe([]);

    // The same under the month rule.
    app(SaveSetting::class)->handle(LeaverChargedThrough::SETTING, LeaverChargedThrough::Month->value);
    expect(lctSettle($fe))->toBe(0)
        ->and($discounts())->toBe([['Nu. 7,500.00', true]]);
});

it('lists a leaver for settlement only when a charge covers a month after the half-year they left in', function (): void {
    ['section' => $section] = lctSchool();
    // A monthly payer billed through August while still in the school, then recorded as leaving on 14 April; and an
    // annual payer with the year charged, leaving the same day.
    app(SaveSetting::class)->handle('fees.default_plan', 'monthly');
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-08-01');
    expect(count(lctRows($karma)))->toBe(6);
    $monthly = lctLeave($karma, '2026-04-14');
    app(SaveSetting::class)->handle('fees.default_plan', 'annual');
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    $annual = lctLeave($pema, '2026-04-14');

    // Under the month rule both are listed: May to August, and May to February.
    expect(NeedsAttention::leavers())->toBe(collect([$monthly->id, $annual->id])->sort()->values()->all());

    // Under the half-year rule the monthly payer's charges end with August: nothing to settle.
    lctHalfYear();
    expect(NeedsAttention::leavers())->toBe([$annual->id])
        ->and(LeaverCharges::toSettle($karma->refresh())->count())->toBe(0)
        ->and(LeaverCharges::toSettle($pema->refresh())->count())->toBe(1);
});

it('shows on the leavers worklist the same cancellation SettleLeaver then makes: LeaverCharges::plan() uses the charged-through day', function (): void {
    ['section' => $section] = lctSchool();
    lctHalfYear();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    // Nu. 1,00,000 paid: March to October are paid, November to February go (Nu. 50,000), by month.
    FeePayments::record([[$pema->student_id, 100_000]]);
    $fe = lctLeave($pema, '2026-04-14');
    $charge = lctTuition($pema);

    $plan = array_map(fn (LeaverCancellation $c): array => [$c->chargeId, $c->amount?->format(), $c->fromMonth?->toDateString(), $c->leavingFrom->toDateString()], LeaverCharges::plan($pema->refresh()));
    expect($plan)->toBe([[$charge->id, null, '2026-11-01', '2026-11-01']]);

    // The worklist shows the day the student left and the month they are charged through.
    Livewire::test(Leavers::class)->assertSee('Pema')->assertSee('14 Apr 2026')->assertSee('August 2026')->assertDontSee('31 Aug 2026')->assertSee(__('fees.attention.charged_through'));
    // Under the month rule: the month they left, never the leaving day again (pilot browser test, Major 9).
    app(SaveSetting::class)->handle(LeaverChargedThrough::SETTING, LeaverChargedThrough::Month->value);
    Livewire::test(Leavers::class)->assertSee('14 Apr 2026')->assertSee('April 2026')->assertSeeInOrder(['14 Apr 2026', 'April 2026']);
    expect(substr_count((string) Livewire::test(Leavers::class)->html(), '14 Apr 2026'))->toBe(1);
    lctHalfYear();

    // Paid in part: the principal decides; the request is what the worklist showed.
    expect(lctSettle($fe))->toBe(1);
    $request = FeeAdjustmentRequest::query()->sole();
    expect([$request->fee_charge_id, $request->amount->format(), $request->months_from?->toDateString(), $request->leaving_from?->toDateString()])
        ->toBe([$charge->id, 'Nu. 50,000.00', '2026-11-01', '2026-11-01']);
});

it('keeps the real leaving day on the settlement\'s mark and on a request waiting for the principal', function (): void {
    ['school' => $school, 'section' => $section, 'principal' => $principal, 'accountant' => $accountant] = lctSchool();
    lctHalfYear();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    // Issued last month: the principal decides (design 6.3).
    FeeCancellations::generateOn($pema, '2026-03-01');
    $fe = lctLeave($pema, '2026-04-14');

    expect(lctSettle($fe, 'Left on 14 April'))->toBe(1);
    $request = FeeAdjustmentRequest::query()->sole();
    expect([$request->status, $request->amount->format(), $request->months_from?->toDateString(), $request->leaving_from?->toDateString(), $request->left_on?->toDateString()])
        ->toBe([AdjustmentRequestStatus::Submitted, 'Nu. 75,000.00', '2026-09-01', '2026-09-01', '2026-04-14'])
        ->and(AuditEvent::query()->where('action', SettleLeaver::AUDIT)->sole()->after)->toBe(['left_on' => '2026-04-14', 'cancelled' => 0, 'requested' => 1]);

    FeeCancellations::approve($school, $request, $principal, $accountant);
    expect(lctCancelled($pema))->toBe([['Nu. 75,000.00', '2026-09-01', '2026-09-01', '2026-04-14']])
        ->and(LeaverCharges::leftOn($pema->id)?->toDateString())->toBe('2026-04-14');
});

it('accepts month and half_year for the setting, refuses anything else, and needs fees.setup.manage', function (): void {
    ['school' => $school] = lctSchool();
    $saved = fn (): string => app(Settings::class)->fresh(LeaverChargedThrough::SETTING)->string(LeaverChargedThrough::SETTING);

    app(SaveSetting::class)->handle(LeaverChargedThrough::SETTING, 'half_year');
    expect($saved())->toBe('half_year');
    app(SaveSetting::class)->handle(LeaverChargedThrough::SETTING, 'month');
    expect($saved())->toBe('month')
        ->and(refusedWith(fn () => app(SaveSetting::class)->handle(LeaverChargedThrough::SETTING, 'term')))->toBe(LeaverChargedThrough::SETTING.'|settings.invalid')
        ->and(refusedWith(fn () => app(SaveSetting::class)->handle(LeaverChargedThrough::SETTING, '')))->toBe(LeaverChargedThrough::SETTING.'|settings.invalid')
        ->and($saved())->toBe('month');

    // On the Calendar screen: the choice, saved; anything else refused under it.
    $screen = Livewire::test(Calendar::class)
        ->assertSee(__('fees.calendar.leaver.label'))
        ->assertSet('leaverChargedThrough', 'month')
        ->set('leaverChargedThrough', 'half_year')
        ->call('saveLeaverRule')
        ->assertSee(__('fees.calendar.leaver.saved'));
    $screen->assertHasNoErrors();
    expect($saved())->toBe('half_year');
    Livewire::test(Calendar::class)->assertSet('leaverChargedThrough', 'half_year')
        ->set('leaverChargedThrough', 'term')->call('saveLeaverRule')->assertHasErrors(['leaverChargedThrough']);
    expect($saved())->toBe('half_year');

    // A principal holds no fees.setup.manage: refused, nothing saved.
    ActsInSchool::signedIn($school, FeeConcessions::userWith($school, Role::Principal));
    expect(fn () => app(SaveSetting::class)->handle(LeaverChargedThrough::SETTING, 'month'))->toThrow(AuthorizationException::class)
        ->and($saved())->toBe('half_year');
});

it('shows on the deposit release form and the principal\'s row what is still to be billed through the half-year for a leaver, and nothing under the month rule (final review A, I3)', function (bool $halfYear, ?string $line): void {
    // A monthly payer, paid up to April, leaves on 14 April; on 20 April the accountant asks to release her deposit.
    Carbon::setTestNow('2026-04-20 10:00:00');
    $fixture = lctSchool('monthly');
    if ($halfYear) {
        lctHalfYear();
    }
    $pema = FeeEnrolments::enrol($fixture['section'], 'Pema');
    FeeDues::generate($pema, '2026-04-14');
    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(25_000))], on: '2026-04-10', ref: 'MB-LCT-9001');
    lctLeave($pema, '2026-04-14');
    app(RecordDeposit::class)->handle(new RecordDepositInput((string) Str::uuid7(), $pema->student_id, Money::ngultrum(12_500), CarbonImmutable::parse('2026-03-12'), PaymentMethod::BankTransfer, FeePayments::account(), 'BT-LCT-1'));
    $student = Student::query()->findOrFail($pema->student_id);
    $today = CarbonImmutable::parse('2026-04-20');

    $still = LeaverCharges::stillToBill([$student->id], $today)[$student->id] ?? null;
    expect($still === null ? null : [$still['through']->toDateString(), $still['amount']->format()])
        ->toBe($halfYear ? ['2026-08-31', 'Nu. 50,000.00'] : null);

    $form = Livewire::test(StudentFees::class, ['student' => $student])->call('openRelease')
        ->assertSee(__('fees.student.release.owed', ['amount' => 'Nu. 0.00']));
    $line === null ? $form->assertDontSee('Still to be billed') : $form->assertSee($line);

    // The screen only: the release is not blocked (an owner question whether it should wait).
    DepositReleases::ask($student->id, 12_500, 0, 0);
    ActsInSchool::signedIn($fixture['school'], $fixture['principal']);
    $row = Livewire::test(DepositReleaseApprovals::class)->assertSee('Pema');
    $line === null ? $row->assertDontSee('Still to be billed') : $row->assertSee($line);
})->with([
    'half-year rule' => [true, 'Still to be billed through August 2026: Nu. 50,000.00'],
    'month rule' => [false, null],
]);

it('says on the Calendar screen when the year has no half-yearly rows, so the half-year rule charges its leavers by the month (final review C, m49; R210)', function (): void {
    ['year' => $year] = lctSchool();
    lctHalfYear();
    Livewire::test(Calendar::class)->assertOk()->assertDontSee(__('fees.calendar.leaver.no_half_years'));

    FeePlanInstalment::query()->where('academic_year_id', $year->id)->where('plan', FeePlan::HalfYearly)->get()->each(fn (FeePlanInstalment $row) => $row->delete());
    Livewire::test(Calendar::class)->assertOk()->assertSee(__('fees.calendar.leaver.no_half_years'));

    // Under the month rule there is nothing to say.
    app(SaveSetting::class)->handle(LeaverChargedThrough::SETTING, LeaverChargedThrough::Month->value);
    Livewire::test(Calendar::class)->assertOk()->assertDontSee(__('fees.calendar.leaver.no_half_years'));
});
