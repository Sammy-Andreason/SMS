<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\ReissueCancelledMonths;
use App\Modules\Fees\Actions\RejectAdjustmentRequest;
use App\Modules\Fees\Actions\SettleAwayMonths;
use App\Modules\Fees\Actions\SettleLeaver;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\LeaverChargedThrough;
use App\Modules\Fees\Ledger\FeesCloseChecks;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\Queries\LeaverCharges;
use App\Modules\Fees\Queries\NeedsAttention;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Modules\People\Actions\ReadmitStudent;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeCancellations;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\LockOrder;

/*
 * A student who left and came back, under the leaver rule (pilot plan F3.2): the months away start the month after
 * the month the leaver is charged through, the half-year they left in under `half_year`, and end the month before the
 * return. The pilot's prices: tuition Nu. 12,500 a month, Nu. 1,50,000 a year. The year's fee months run March 2026 to
 * February 2027; the half-years are March to August and September to February. Today is 15 November 2026.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * FeeDues' school with tuition only, Nu. 12,500 a month from March 2026, $plan the default plan, $rates the plan
 * discounts (none unless given), a principal; the accountant signed in.
 *
 * @param  array<string, string>  $rates
 * @param  array<string, int>  $days
 * @return array{school: School, accountant: User, principal: User, section: Section}
 */
function lrtSchool(string $plan = 'annual', array $rates = [], array $days = []): array
{
    $fixture = FeeDues::school(publish: false);
    $draft = FeeScheduleVersion::query()->where('academic_year_id', $fixture['year']->id)->with('terms')->sole();
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'),
        [['head_id' => FeeDues::head('TUI')->id, 'class_id' => null, 'amount' => Money::ngultrum(12_500)]], [...$draft->rates(), ...$rates], $days);
    app(SaveSetting::class)->handle('fees.default_plan', $plan);
    $principal = FeeConcessions::userWith($fixture['school'], Role::Principal);
    ActsInSchool::signedIn($fixture['school'], $fixture['accountant']);

    return ['school' => $fixture['school'], 'accountant' => $fixture['accountant'], 'principal' => $principal, 'section' => $fixture['section']];
}

function lrtRule(LeaverChargedThrough $rule): void
{
    app(SaveSetting::class)->handle(LeaverChargedThrough::SETTING, $rule->value);
}

/** $enrolment's student leaves on $on (SaveStudent: the enrolment closes, status left); its fee enrolment. */
function lrtLeave(Enrolment $enrolment, string $on): FeeEnrolment
{
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => $on], Student::query()->findOrFail($enrolment->student_id));

    return FeeEnrolments::ensure($enrolment->refresh());
}

/** $enrolment's student comes back on $on into the section they first had. */
function lrtBack(Enrolment $enrolment, string $on): void
{
    $section = Enrolment::query()->with('placements.section')->findOrFail($enrolment->id)->placements->sortBy('starts_on')->first()->section ?? throw new LogicException('not placed');
    app(ReadmitStudent::class)->handle(Student::query()->findOrFail($enrolment->student_id), $section, CarbonImmutable::parse($on));
}

/**
 * $fe settled, and each request it wrote approved by the principal.
 *
 * @param  array{school: School, principal: User, accountant: User}  $fixture
 */
function lrtSettle(array $fixture, FeeEnrolment $fe): int
{
    $made = app(SettleLeaver::class)->handle($fe, 'Left the school');
    lrtApproveAll($fixture);

    return $made;
}

/** @param  array{school: School, principal: User, accountant: User}  $fixture */
function lrtApproveAll(array $fixture): void
{
    foreach (FeeAdjustmentRequest::query()->where('status', AdjustmentRequestStatus::Submitted)->orderBy('id')->get() as $request) {
        FeeCancellations::approve($fixture['school'], $request, $fixture['principal'], $fixture['accountant']);
    }
}

/**
 * The Away list's months for $fe as [left, first month away, back] for each gap; [] when not listed.
 *
 * @return list<array{string, string, string}>
 */
function lrtAway(FeeEnrolment $fe): array
{
    return array_map(fn (array $m): array => [$m['left']->toDateString(), $m['from']->toDateString(), $m['back']->toDateString()], NeedsAttention::away()[$fe->id] ?? []);
}

/**
 * The months away LeaverCharges reads for $enrolment, as [left, first month away, back] for each gap.
 *
 * @return list<array{string, string, string}>
 */
function lrtAways(Enrolment $enrolment): array
{
    $enrolment = Enrolment::query()->findOrFail($enrolment->id);

    return array_map(fn (array $m): array => [$m['left']->toDateString(), $m['from']->toDateString(), $m['back']->toDateString()], LeaverCharges::awaysOf($enrolment, $enrolment->placements()->get()));
}

/**
 * The cancellations in force on $enrolment's charges as [amount, leaving from, leaving to, left on].
 *
 * @return list<array{string, string|null, string|null, string|null}>
 */
function lrtCancelled(Enrolment $enrolment): array
{
    return array_values(Outstanding::inForce()->where('fee_charge_adjustments.kind', AdjustmentKind::Cancellation)
        ->whereIn('fee_charge_adjustments.fee_charge_id', FeeCharge::query()->where('enrolment_id', $enrolment->id)->select('id'))->orderBy('fee_charge_adjustments.leaving_from')->get()
        ->map(fn (FeeChargeAdjustment $a): array => [$a->amount->format(), $a->leaving_from?->toDateString(), $a->leaving_to?->toDateString(), $a->left_on?->toDateString()])->all());
}

/** What $enrolment owes on its tuition, in all. */
function lrtOwed(Enrolment $enrolment): string
{
    return Money::sum(FeeCharge::query()->where('enrolment_id', $enrolment->id)->get()->map(fn (FeeCharge $charge): Money => Outstanding::ofCharge($charge))->values()->all())->format();
}

/** Whether the close check `fees.away_waiting` passes for $month. */
function lrtAwayCheckPasses(string $month): bool
{
    $checks = array_values(array_filter(app(FeesCloseChecks::class)->forMonth(CarbonImmutable::parse($month)), fn (CloseCheckResult $r): bool => $r->name === FeesCloseChecks::AWAY_WAITING));

    return $checks[0]->passed;
}

/** An annual payer in $section with the year charged (Nu. 1,50,000), unpaid. */
function lrtAnnual(Section $section, string $name): Enrolment
{
    $enrolment = FeeEnrolments::enrol($section, $name);
    FeeDues::generate($enrolment, '2026-03-01');

    return $enrolment;
}

it('finds no month away for a student who left on 14 April and came back in June under the half-year rule', function (): void {
    ['section' => $section] = lrtSchool();
    lrtRule(LeaverChargedThrough::HalfYear);
    $pema = lrtAnnual($section, 'Pema');
    $fe = lrtLeave($pema, '2026-04-14');
    lrtBack($pema, '2026-06-08');

    // Charged through 31 August: June is inside the half-year she left in, so nothing was away. Nothing listed, nothing
    // to settle, the close of April not held, and the year still owed whole.
    expect(lrtAways($pema))->toBe([])
        ->and(lrtAway($fe))->toBe([])
        ->and(refusedWith(fn () => app(SettleAwayMonths::class)->handle($fe, 'Away in May')))->toBe('enrolment|fees.away.none')
        ->and(lrtAwayCheckPasses('2026-04-01'))->toBeTrue()
        ->and(lrtCancelled($pema))->toBe([])
        ->and(lrtOwed($pema))->toBe('Nu. 150,000.00');

    // Under the month rule the same gap has May away.
    lrtRule(LeaverChargedThrough::Month);
    expect(lrtAway($fe))->toBe([['2026-04-14', '2026-05-01', '2026-06-01']]);
});

it('cancels September only for one who left on 14 April, was never settled, and came back in October', function (): void {
    $fixture = lrtSchool();
    lrtRule(LeaverChargedThrough::HalfYear);
    $pema = lrtAnnual($fixture['section'], 'Pema');
    $fe = lrtLeave($pema, '2026-04-14');
    lrtBack($pema, '2026-10-05');

    // May to August are charged by the rule; September is the one month away. April's close is held until it is settled.
    expect(lrtAway($fe))->toBe([['2026-04-14', '2026-09-01', '2026-10-01']])
        ->and(lrtAwayCheckPasses('2026-04-01'))->toBeFalse()
        ->and(lrtAwayCheckPasses('2026-03-01'))->toBeTrue();

    // Issued for the year in March: September's share, Nu. 12,500, goes to the principal (design 6.3), then is cancelled,
    // marked as a month away.
    expect(app(SettleAwayMonths::class)->handle($fe, 'Away in September'))->toBe(1)
        ->and(FeeAdjustmentRequest::query()->where('status', AdjustmentRequestStatus::Submitted)->sole()->amount->format())->toBe('Nu. 12,500.00')
        ->and(lrtAway($fe))->toBe([]);
    lrtApproveAll($fixture);
    expect(lrtCancelled($pema))->toBe([['Nu. 12,500.00', '2026-09-01', '2026-09-01', '2026-04-14']])
        ->and(lrtOwed($pema))->toBe('Nu. 137,500.00')
        ->and(lrtAway($fe))->toBe([])
        ->and(lrtAwayCheckPasses('2026-04-01'))->toBeTrue()
        ->and(AuditEvent::query()->where('action', SettleAwayMonths::AUDIT)->sole()->after)
        ->toMatchArray(['away' => [['left_on' => '2026-04-14', 'from' => '2026-09-01', 'back' => '2026-10-01']], 'cancelled' => 0, 'requested' => 1])
        ->and(app(SettleAwayMonths::class)->handle($fe, 'Again'))->toBe(0);
});

it('re-issues from November for a settled leaver of April who comes back in November: September and October stay cancelled', function (): void {
    $fixture = lrtSchool();
    lrtRule(LeaverChargedThrough::HalfYear);
    $pema = lrtAnnual($fixture['section'], 'Pema');
    $fe = lrtLeave($pema, '2026-04-14');
    expect(lrtSettle($fixture, $fe))->toBe(1)
        ->and(lrtCancelled($pema))->toBe([['Nu. 75,000.00', '2026-09-01', null, '2026-04-14']]);
    lrtBack($pema, '2026-11-02');

    // The Re-admitted list: back in November, September the first month that stays cancelled.
    expect(array_map(fn (array $m): array => [$m['back']->toDateString(), $m['away']?->toDateString()], NeedsAttention::readmitted()))->toBe([$fe->id => ['2026-11-01', '2026-09-01']]);

    expect(app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-11-01'), 'Back from 2 November'))->toBe(1)
        // September and October (Nu. 25,000) cancelled again as months away; November to February owed again.
        ->and(lrtCancelled($pema))->toBe([['Nu. 25,000.00', '2026-09-01', '2026-10-01', null]])
        ->and(lrtOwed($pema))->toBe('Nu. 125,000.00')
        ->and(AuditEvent::query()->where('action', ReissueCancelledMonths::AUDIT)->sole()->after)->toEqualCanonicalizing(['from_month' => '2026-11-01', 'reversed' => 1, 'away' => 1])
        // The gap's months away are September and October, and the re-issue dealt with the one charge for them:
        // nothing on the Away list, nothing more to re-issue, and the close of April not held.
        ->and(lrtAways($pema))->toBe([['2026-04-14', '2026-09-01', '2026-11-01']])
        ->and(lrtAway($fe))->toBe([])
        ->and(NeedsAttention::readmitted())->toBe([])
        ->and(lrtAwayCheckPasses('2026-04-01'))->toBeTrue();
});

it('re-issues the whole settlement for a settled leaver of April who comes back in June: no month away', function (): void {
    $fixture = lrtSchool();
    lrtRule(LeaverChargedThrough::HalfYear);
    $pema = lrtAnnual($fixture['section'], 'Pema');
    $fe = lrtLeave($pema, '2026-04-14');
    lrtSettle($fixture, $fe);
    lrtBack($pema, '2026-06-08');

    expect(array_map(fn (array $m): array => [$m['back']->toDateString(), $m['away']?->toDateString()], NeedsAttention::readmitted()))->toBe([$fe->id => ['2026-06-01', null]])
        ->and(app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-06-01'), 'Back from 8 June'))->toBe(1)
        ->and(lrtCancelled($pema))->toBe([])
        ->and(lrtOwed($pema))->toBe('Nu. 150,000.00')
        ->and(AuditEvent::query()->where('action', ReissueCancelledMonths::AUDIT)->sole()->after)->toEqualCanonicalizing(['from_month' => '2026-06-01', 'reversed' => 1, 'away' => 0])
        ->and(lrtAways($pema))->toBe([])
        ->and(lrtAway($fe))->toBe([]);
});

it('keeps today\'s months away and re-issue while the setting is month', function (): void {
    $fixture = lrtSchool();
    expect(LeaverCharges::rule())->toBe(LeaverChargedThrough::Month);
    $section = $fixture['section'];

    // Back in June, never settled: May away.
    $pema = lrtAnnual($section, 'Pema');
    $june = lrtLeave($pema, '2026-04-14');
    lrtBack($pema, '2026-06-08');

    // Back in October, never settled: May to September away, Nu. 62,500 cancelled.
    $karma = lrtAnnual($section, 'Karma');
    $october = lrtLeave($karma, '2026-04-14');
    lrtBack($karma, '2026-10-05');

    expect(lrtAway($june))->toBe([['2026-04-14', '2026-05-01', '2026-06-01']])
        ->and(lrtAway($october))->toBe([['2026-04-14', '2026-05-01', '2026-10-01']]);
    expect(app(SettleAwayMonths::class)->handle($october, 'Away May to September'))->toBe(1);
    lrtApproveAll($fixture);
    expect(lrtCancelled($karma))->toBe([['Nu. 62,500.00', '2026-05-01', '2026-09-01', '2026-04-14']])
        ->and(lrtOwed($karma))->toBe('Nu. 87,500.00');

    // Settled (May to February, Nu. 1,25,000), back in November: May to October stay cancelled (Nu. 75,000).
    $sonam = lrtAnnual($section, 'Sonam');
    $november = lrtLeave($sonam, '2026-04-14');
    lrtSettle($fixture, $november);
    expect(lrtCancelled($sonam))->toBe([['Nu. 125,000.00', '2026-05-01', null, '2026-04-14']]);
    lrtBack($sonam, '2026-11-02');
    expect(app(ReissueCancelledMonths::class)->handle($november, CarbonImmutable::parse('2026-11-01'), 'Back from 2 November'))->toBe(1)
        ->and(lrtCancelled($sonam))->toBe([['Nu. 75,000.00', '2026-05-01', '2026-10-01', null]])
        ->and(lrtOwed($sonam))->toBe('Nu. 75,000.00')
        ->and(lrtAway($november))->toBe([]);
});

it('cancels September\'s monthly charge only for a monthly payer who left on 14 April and came back in October, never settled', function (): void {
    ['section' => $section] = lrtSchool('monthly');
    lrtRule(LeaverChargedThrough::HalfYear);
    $pema = FeeEnrolments::enrol($section, 'Pema');
    $fe = lrtLeave($pema, '2026-04-14');
    lrtBack($pema, '2026-10-05');
    FeeDues::generate($pema, '2026-11-15');
    expect(FeeCharge::query()->where('enrolment_id', $pema->id)->count())->toBe(9);

    expect(lrtAway($fe))->toBe([['2026-04-14', '2026-09-01', '2026-10-01']])
        ->and(app(SettleAwayMonths::class)->handle($fe, 'Away in September'))->toBe(1);
    $september = FeeCancellations::chargeFor($pema, '2026-09-01');
    expect(Outstanding::ofCharge($september)->format())->toBe('Nu. 0.00')
        ->and(Outstanding::ofCharge(FeeCancellations::chargeFor($pema, '2026-08-01'))->format())->toBe('Nu. 12,500.00')
        ->and(lrtOwed($pema))->toBe('Nu. 100,000.00')
        ->and(lrtAway($fe))->toBe([]);
});

it('reads each gap by its own leaving day: back in June has none away, left again in July and back in October has September; a third leaving changes neither', function (): void {
    $fixture = lrtSchool();
    lrtRule(LeaverChargedThrough::HalfYear);
    $pema = lrtAnnual($fixture['section'], 'Pema');
    $fe = lrtLeave($pema, '2026-04-14');
    lrtBack($pema, '2026-06-08');
    lrtLeave($pema, '2026-07-10');
    lrtBack($pema, '2026-10-05');
    // Left once more on 20 November, in the second half-year: charged through February, nothing to settle.
    lrtLeave($pema, '2026-11-20');

    expect(lrtAways($pema))->toBe([['2026-07-10', '2026-09-01', '2026-10-01']])
        ->and(lrtAway($fe))->toBe([['2026-07-10', '2026-09-01', '2026-10-01']])
        ->and(app(SettleLeaver::class)->handle($fe, 'Left again'))->toBe(0)
        ->and(app(SettleAwayMonths::class)->handle($fe, 'Away in September'))->toBe(1);
    lrtApproveAll($fixture);
    expect(lrtCancelled($pema))->toBe([['Nu. 12,500.00', '2026-09-01', '2026-09-01', '2026-07-10']])
        ->and(lrtAway($fe))->toBe([]);
});

it('keeps the plan discount of an annual payer who paid in time, left in April and came back in October: nothing offered, nothing cancelled (R198)', function (): void {
    ['section' => $section] = lrtSchool(rates: ['annual' => '0.05'], days: ['annual' => 30]);
    lrtRule(LeaverChargedThrough::HalfYear);
    $pema = lrtAnnual($section, 'Pema');
    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(142_500))], on: '2026-03-20');
    $discounts = fn (): array => Outstanding::inForce()->where('fee_charge_adjustments.kind', AdjustmentKind::PlanDiscount)
        ->whereIn('fee_charge_adjustments.fee_charge_id', FeeCharge::query()->where('enrolment_id', $pema->id)->select('id'))->get()
        ->map(fn (FeeChargeAdjustment $a): string => $a->amount->format())->all();
    expect($discounts())->toBe(['Nu. 7,500.00']);

    $fe = lrtLeave($pema, '2026-04-14');
    lrtBack($pema, '2026-10-05');

    // September is a month away, but what the family paid less the discount settles the year: nothing is owed, so
    // nothing is offered or cancelled, and the 5% stays.
    expect(lrtAways($pema))->toBe([['2026-04-14', '2026-09-01', '2026-10-01']])
        ->and(lrtAway($fe))->toBe([])
        ->and(app(SettleAwayMonths::class)->handle($fe, 'Away in September'))->toBe(0)
        ->and(lrtCancelled($pema))->toBe([])
        ->and($discounts())->toBe(['Nu. 7,500.00'])
        ->and(lrtOwed($pema))->toBe('Nu. 0.00')
        ->and(Outstanding::advancePerStudent())->toBe([])
        ->and(lrtAwayCheckPasses('2026-04-01'))->toBeTrue();
});

it('re-issues as the settlement took when the rule changed between the settlement and the return (R208)', function (): void {
    $fixture = lrtSchool();
    $pema = lrtAnnual($fixture['section'], 'Pema');
    $fe = lrtLeave($pema, '2026-04-14');
    // Settled under the month rule: May to February cancelled. Then the school moves to the half-year rule.
    lrtSettle($fixture, $fe);
    lrtRule(LeaverChargedThrough::HalfYear);
    lrtBack($pema, '2026-11-02');

    // The re-issue follows the settlement's marks: May to October stay cancelled, as the principal approved them.
    expect(array_map(fn (array $m): array => [$m['back']->toDateString(), $m['away']?->toDateString()], NeedsAttention::readmitted()))->toBe([$fe->id => ['2026-11-01', '2026-05-01']])
        ->and(app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-11-01'), 'Back from 2 November'))->toBe(1)
        ->and(lrtCancelled($pema))->toBe([['Nu. 75,000.00', '2026-05-01', '2026-10-01', null]])
        ->and(lrtOwed($pema))->toBe('Nu. 75,000.00')
        // The gap keeps the first month away the settlement took, May, whatever today's rule (F3.2 review I1).
        ->and(lrtAways($pema))->toBe([['2026-04-14', '2026-05-01', '2026-11-01']])
        ->and(lrtAway($fe))->toBe([])
        ->and(lrtAwayCheckPasses('2026-04-01'))->toBeTrue();
});

it('keeps the months a half-year settlement charged when the school then moves to the month rule: a settled and re-issued returner is offered nothing (F3.2 review I1)', function (string $plan, string $owed): void {
    $fixture = lrtSchool($plan);
    lrtRule(LeaverChargedThrough::HalfYear);
    // Charged through November before the leaving is recorded (on 14 April, entered late), so the settlement has the
    // second half-year's charges to cancel from September.
    $pema = FeeEnrolments::enrol($fixture['section'], 'Pema');
    FeeDues::generate($pema, '2026-11-15');
    $fe = lrtLeave($pema, '2026-04-14');
    lrtSettle($fixture, $fe);
    lrtBack($pema, '2026-11-02');
    app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-11-01'), 'Back from 2 November');
    FeeDues::generate($pema, '2026-11-15');
    expect(lrtOwed($pema))->toBe($owed);

    // The school moves to the month rule. May to August were charged under the rule the principal approved: they are
    // not offered as months away, and April's close is not held for them.
    lrtRule(LeaverChargedThrough::Month);
    expect(lrtAways($pema))->toBe([['2026-04-14', '2026-09-01', '2026-11-01']])
        ->and(lrtAway($fe))->toBe([])
        ->and(lrtAwayCheckPasses('2026-04-01'))->toBeTrue()
        ->and(lrtOwed($pema))->toBe($owed);
})->with([
    // March to August, then November to February (Nu. 1,25,000); monthly, March to August and November (Nu. 87,500).
    'half-yearly' => ['half_yearly', 'Nu. 125,000.00'],
    'monthly' => ['monthly', 'Nu. 87,500.00'],
]);

it('keeps September as the one month away of a returner settled as away under the half-year rule, after a move to the month rule, and May after a move the other way (F3.2 review I1)', function (): void {
    $fixture = lrtSchool();
    lrtRule(LeaverChargedThrough::HalfYear);
    $pema = lrtAnnual($fixture['section'], 'Pema');
    $fe = lrtLeave($pema, '2026-04-14');
    lrtBack($pema, '2026-10-05');
    app(SettleAwayMonths::class)->handle($fe, 'Away in September');
    lrtApproveAll($fixture);

    lrtRule(LeaverChargedThrough::Month);
    expect(lrtAways($pema))->toBe([['2026-04-14', '2026-09-01', '2026-10-01']])
        ->and(lrtAway($fe))->toBe([])
        ->and(lrtAwayCheckPasses('2026-04-01'))->toBeTrue()
        ->and(lrtOwed($pema))->toBe('Nu. 137,500.00');

    // Settled as away under the month rule (May to September), then the school moves to the half-year rule.
    $karma = lrtAnnual($fixture['section'], 'Karma');
    $other = lrtLeave($karma, '2026-04-14');
    lrtBack($karma, '2026-10-05');
    app(SettleAwayMonths::class)->handle($other, 'Away May to September');
    lrtApproveAll($fixture);
    lrtRule(LeaverChargedThrough::HalfYear);
    expect(lrtAways($karma))->toBe([['2026-04-14', '2026-05-01', '2026-10-01']])
        ->and(lrtAway($other))->toBe([])
        ->and(lrtOwed($karma))->toBe('Nu. 87,500.00');
});

it('cancels September\'s share only for a quarterly or half-yearly payer who left on 14 April and came back in October, never settled', function (string $plan): void {
    $fixture = lrtSchool($plan);
    lrtRule(LeaverChargedThrough::HalfYear);
    $pema = FeeEnrolments::enrol($fixture['section'], 'Pema');
    FeeDues::generate($pema, '2026-04-01');
    $fe = lrtLeave($pema, '2026-04-14');
    lrtBack($pema, '2026-10-05');
    FeeDues::generate($pema, '2026-11-15');

    expect(lrtAway($fe))->toBe([['2026-04-14', '2026-09-01', '2026-10-01']])
        ->and(app(SettleAwayMonths::class)->handle($fe, 'Away in September'))->toBe(1);
    lrtApproveAll($fixture);
    expect(lrtCancelled($pema))->toBe([['Nu. 12,500.00', '2026-09-01', '2026-09-01', '2026-04-14']])
        ->and(lrtAway($fe))->toBe([]);
})->with(['quarterly', 'half_yearly']);

it('keeps offering a month the principal refused to cancel, under an unchanged rule: a part settled gap starts at its first month asked (R213)', function (): void {
    $fixture = lrtSchool('monthly');
    // Each month charged on its own first day before the leaving is recorded (on 14 April, entered late); back on 2
    // November.
    $pema = FeeEnrolments::enrol($fixture['section'], 'Pema');
    foreach (range(3, 11) as $month) {
        FeeDues::generate($pema, sprintf('2026-%02d-01', $month));
    }
    $fe = lrtLeave($pema, '2026-04-14');
    lrtBack($pema, '2026-11-02');
    expect(lrtAway($fe))->toBe([['2026-04-14', '2026-05-01', '2026-11-01']])
        ->and(app(SettleAwayMonths::class)->handle($fe, 'Away May to October'))->toBe(6);

    // Each month was issued in an earlier month, so each waits for the principal, who refuses May and approves the rest.
    $may = FeeAdjustmentRequest::query()->where('status', AdjustmentRequestStatus::Submitted)->where('leaving_from', '2026-05-01')->sole();
    FeeConcessions::decideAs($fixture['school'], $fixture['principal'], $fixture['accountant'], fn (): FeeAdjustmentRequest => app(RejectAdjustmentRequest::class)->handle($may, 'She attended in May'));
    lrtApproveAll($fixture);

    // The gap still starts in May: May is offered again (its close held), never silently dropped.
    expect(lrtAways($pema))->toBe([['2026-04-14', '2026-05-01', '2026-11-01']])
        ->and(lrtAway($fe))->toBe([['2026-04-14', '2026-05-01', '2026-11-01']])
        ->and(lrtAwayCheckPasses('2026-04-01'))->toBeFalse();
});

it('follows today\'s rule when the only settlement of a gap was a request the principal refused, after a move to the half-year rule (final review C, A1)', function (): void {
    $fixture = lrtSchool();
    $pema = lrtAnnual($fixture['section'], 'Pema');
    $fe = lrtLeave($pema, '2026-04-14');
    lrtBack($pema, '2026-10-05');

    // Under the month rule May to September are away; asked, then refused: nothing was settled.
    expect(lrtAway($fe))->toBe([['2026-04-14', '2026-05-01', '2026-10-01']])
        ->and(app(SettleAwayMonths::class)->handle($fe, 'Away May to September'))->toBe(1);
    $asked = FeeAdjustmentRequest::query()->where('status', AdjustmentRequestStatus::Submitted)->sole();
    expect($asked->amount->format())->toBe('Nu. 62,500.00');
    FeeConcessions::decideAs($fixture['school'], $fixture['principal'], $fixture['accountant'], fn (): FeeAdjustmentRequest => app(RejectAdjustmentRequest::class)->handle($asked, 'Ask again later'));

    // The school moves to the half-year rule: only September is away now, and a waiting request alone pins nothing either.
    lrtRule(LeaverChargedThrough::HalfYear);
    expect(lrtAway($fe))->toBe([['2026-04-14', '2026-09-01', '2026-10-01']])
        ->and(app(SettleAwayMonths::class)->handle($fe, 'Away in September'))->toBe(1)
        ->and(FeeAdjustmentRequest::query()->where('status', AdjustmentRequestStatus::Submitted)->sole()->amount->format())->toBe('Nu. 12,500.00')
        ->and(lrtAway($fe))->toBe([]);
});

it('gives a 20% discount back when a re-issue undoes a leaver\'s settlement that took it (R181 at a rate above a month\'s share; ledger m45)', function (): void {
    $fixture = lrtSchool(rates: ['annual' => '0.20'], days: ['annual' => 30]);
    $pema = lrtAnnual($fixture['section'], 'Pema');
    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(120_000))], on: '2026-03-20');
    $discounts = fn (): array => array_values(FeeChargeAdjustment::query()->where('kind', AdjustmentKind::PlanDiscount)
        ->whereIn('fee_charge_id', FeeCharge::query()->where('enrolment_id', $pema->id)->select('id'))->orderBy('id')->get()
        ->map(fn (FeeChargeAdjustment $a): string => $a->amount->format().($a->reverses_adjustment_id === null ? ' given' : ' taken back'))->all());
    expect($discounts())->toBe(['Nu. 30,000.00 given'])->and(lrtOwed($pema))->toBe('Nu. 0.00');

    // The fixture's year ends on 15 December, so the leaver of January the review names cannot be made; at 20% a
    // leaver of December reaches the same path. Left on 10 December: January and February (Nu. 25,000) can be
    // cancelled whole and still cover what was paid, so the settlement cancels them, the discount (Nu. 30,000, more
    // than the months) is taken back, and Nu. 5,000 is owed.
    Carbon::setTestNow('2026-12-11 10:00:00');
    $fe = lrtLeave($pema, '2026-12-10');
    expect(lrtSettle($fixture, $fe))->toBe(1)
        ->and($discounts())->toBe(['Nu. 30,000.00 given', 'Nu. 30,000.00 taken back'])
        ->and(lrtOwed($pema))->toBe('Nu. 5,000.00');

    // Back on 14 December: the re-issue reverses the cancellation and the rule gives the discount again.
    Carbon::setTestNow('2026-12-14 10:00:00');
    lrtBack($pema, '2026-12-14');
    app(ReissueCancelledMonths::class)->handle(FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole(), CarbonImmutable::parse('2026-12-01'), 'Came back');
    expect($discounts())->toBe(['Nu. 30,000.00 given', 'Nu. 30,000.00 taken back', 'Nu. 30,000.00 given'])
        ->and(lrtCancelled($pema))->toBe([])
        ->and(lrtOwed($pema))->toBe('Nu. 0.00');
});

it('reads the half-years under a share lock on the calendar, after the student and the fee enrolments, when it settles a leaver and the months away (final review C, m50, m55)', function (): void {
    $fixture = lrtSchool();
    lrtRule(LeaverChargedThrough::HalfYear);
    $pema = lrtAnnual($fixture['section'], 'Pema');
    $fe = lrtLeave($pema, '2026-04-14');
    lrtBack($pema, '2026-10-05');
    $karma = lrtAnnual($fixture['section'], 'Karma');
    $left = lrtLeave($karma, '2026-04-14');

    $away = LockOrder::record(fn () => app(SettleAwayMonths::class)->handle($fe, 'Away in September'));
    $leaver = LockOrder::record(fn () => app(SettleLeaver::class)->handle($left, 'Left the school'));

    foreach ([$away, $leaver] as $locks) {
        expect(array_slice($locks, 0, 4))->toBe(['students key share', 'enrolments share', 'fee_enrolments update', 'fee_plan_instalments share']);
    }
});

it('holds the close for a returner\'s months away by the month rule under the half-year rule when the year has no half-yearly rows, and lets Settle clear it (final review C, m57; R210)', function (): void {
    $fixture = lrtSchool();
    lrtRule(LeaverChargedThrough::HalfYear);
    FeePlanInstalment::query()->where('academic_year_id', $fixture['section']->academic_year_id)->where('plan', FeePlan::HalfYearly)->get()->each(fn (FeePlanInstalment $row) => $row->delete());
    $pema = lrtAnnual($fixture['section'], 'Pema');
    $fe = lrtLeave($pema, '2026-04-14');
    lrtBack($pema, '2026-10-05');

    // No half-year holds 14 April: the month rule, so May to September are away, and April's close is held.
    expect(lrtAway($fe))->toBe([['2026-04-14', '2026-05-01', '2026-10-01']])
        ->and(lrtAwayCheckPasses('2026-04-01'))->toBeFalse()
        ->and(app(SettleAwayMonths::class)->handle($fe, 'Away May to September'))->toBe(1)
        ->and(lrtAway($fe))->toBe([]);
});

it('settles nothing for a gap whose return still waits for its re-issue under the half-year rule, and holds the close until the re-issue (final review C, m58)', function (): void {
    $fixture = lrtSchool();
    lrtRule(LeaverChargedThrough::HalfYear);
    $pema = lrtAnnual($fixture['section'], 'Pema');
    // Nu. 1,00,000 paid: March to October. Left on 14 April: the half-year rule keeps March to August, September and
    // October are paid and left alone, so the settlement cancels November to February only.
    $payment = FeePayments::record([[$pema->student_id, 100_000]]);
    $fe = lrtLeave($pema, '2026-04-14');
    expect(lrtSettle($fixture, $fe))->toBe(1)
        ->and(lrtCancelled($pema))->toBe([['Nu. 50,000.00', '2026-11-01', null, '2026-04-14']]);
    lrtBack($pema, '2026-11-02');

    // The payment voided after the return (a bounced transfer): September and October are owed again and away, while
    // November's mark still waits for the re-issue. Settle does nothing for that gap and April's close is held.
    app(VoidPayment::class)->handle($payment, 'The transfer was reversed');
    expect(lrtAway($fe))->toBe([['2026-04-14', '2026-09-01', '2026-11-01']])
        ->and(NeedsAttention::away()[$fe->id][0]['reissue_first'])->toBeTrue()
        ->and(lrtAwayCheckPasses('2026-04-01'))->toBeFalse()
        ->and(app(SettleAwayMonths::class)->handle($fe, 'Away September and October'))->toBe(0)
        ->and(FeeAdjustmentRequest::query()->where('status', AdjustmentRequestStatus::Submitted)->exists())->toBeFalse()
        ->and(lrtCancelled($pema))->toBe([['Nu. 50,000.00', '2026-11-01', null, '2026-04-14']]);

    // Re-issued: November on is owed again. The settlement's marks began in November, the month she came back, so the
    // re-issue has no month away to cancel again: September and October, kept because they were paid, stay owed now
    // the payment is void (ruling M1, owner decision D1: the Away list offers none of it; accounts may cancel by
    // hand). The re-issue dealt with the charge for this return, so nothing is listed or held.
    app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-11-01'), 'Back from 2 November');
    expect(lrtCancelled($pema))->toBe([])
        ->and(lrtOwed($pema))->toBe('Nu. 150,000.00')
        ->and(lrtAway($fe))->toBe([])
        ->and(lrtAwayCheckPasses('2026-04-01'))->toBeTrue();
});
