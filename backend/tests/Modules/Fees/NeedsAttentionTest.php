<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\AcceptClassPrice;
use App\Modules\Fees\Actions\AddAdHocCharge;
use App\Modules\Fees\Actions\CancelCharge;
use App\Modules\Fees\Actions\CorrectClassPrice;
use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\ReissueCancelledMonths;
use App\Modules\Fees\Actions\RejectAdjustmentRequest;
use App\Modules\Fees\Actions\RejectRefund;
use App\Modules\Fees\Actions\ReleaseAllocation;
use App\Modules\Fees\Actions\ReverseAdjustment;
use App\Modules\Fees\Actions\SetFeePlan;
use App\Modules\Fees\Actions\SettleAwayMonths;
use App\Modules\Fees\Actions\SettleLeaver;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\Actions\VoidRefund;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\CancellationStep;
use App\Modules\Fees\Calculation\LeaverCancellation;
use App\Modules\Fees\Calculation\LeaverSettlement;
use App\Modules\Fees\CancellationStepKind;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Ledger\FeesCloseChecks;
use App\Modules\Fees\Livewire\NeedsAttention;
use App\Modules\Fees\Livewire\StudentFees;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeChargeReissue;
use App\Modules\Fees\Models\FeeClassAcceptance;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeEnrolmentPlan;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\Queries\ChargeFactsReader;
use App\Modules\Fees\Queries\LeaverCharges;
use App\Modules\Fees\Queries\NeedsAttention as Worklist;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\Support\MonthLabels;
use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\People\Actions\ChangeClass;
use App\Modules\People\Actions\ChangeSection;
use App\Modules\People\Actions\ReadmitStudent;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Database\Transactions;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeCancellations;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\FeeRefunds;
use Tests\Support\LockOrder;
use Tests\Support\Periods;

/*
 * The Needs attention worklist (design 4.3, 7.1): leavers to settle, re-admitted students to re-issue, class
 * corrections, enrolments on the default plan and advance to apply, each row with its one action.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * The worklist's tab $tab as a test component.
 *
 * @return Testable<Component>
 */
function naPage(string $tab): Testable
{
    return Livewire::test(match ($tab) {
        'readmitted' => NeedsAttention\Readmitted::class,
        'away' => NeedsAttention\Away::class,
        'class' => NeedsAttention\ClassCorrections::class,
        'plan' => NeedsAttention\DefaultPlans::class,
        'advance' => NeedsAttention\Advance::class,
        default => NeedsAttention\Leavers::class,
    });
}

/** Karma enrolled in $section (VI) from March, her March tuition charged at VI's price. */
function naChargeInSix(Section $section): FeeCharge
{
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-03-01');

    return FeeCharge::query()->where('enrolment_id', $karma->id)->sole();
}

/** The section $enrolment was first placed in. */
function naSection(Enrolment $enrolment): Section
{
    return Enrolment::query()->with('placements.section')->findOrFail($enrolment->id)->placements->sortBy('starts_on')->first()->section ?? throw new LogicException('not placed');
}

it('a class correction appears on the worklist', function (): void {
    ['school' => $school, 'year' => $year, 'section' => $section] = FeeDues::school(publish: false);
    // Tuition priced by class: Nu. 14,000 in V, Nu. 16,000 in VI.
    $five = SchoolClass::query()->where('name', 'V')->sole();
    $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
    $sixA = sectionIn($year, $six, 'A');
    $draft = FeeScheduleVersion::query()->where('academic_year_id', $year->id)->with(['lines', 'terms'])->sole();
    $tui = FeeDues::head('TUI');
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'), [
        ['head_id' => $tui->id, 'class_id' => $five->id, 'amount' => Money::ngultrum(14_000)],
        ['head_id' => $tui->id, 'class_id' => $six->id, 'amount' => Money::ngultrum(16_000)],
    ], $draft->rates());
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    $march = FeeCharge::query()->sole();
    expect(Worklist::classCorrections()->count())->toBe(0);

    // Pema was in VI all along (O9): March was priced for V.
    app(ChangeClass::class)->handle($pema, $sixA);
    $page = naPage('class');
    $page->assertSee('Tuition, March 2026')->assertSee(__('fees.attention.tabs.class', ['count' => 1]));
    expect(Worklist::classCorrections()->pluck('id')->all())->toBe([$march->id]);

    // Accepted as charged, with a reason: off the list, and on record for class VI.
    $page->call('runRowAction', 'accept', $march->id, 'The family agreed to the V price for March')->assertHasNoErrors();
    $accepted = FeeClassAcceptance::query()->sole();
    expect([$accepted->fee_charge_id, $accepted->class_id, $accepted->reason])->toBe([$march->id, $six->id, 'The family agreed to the V price for March'])
        ->and(Worklist::classCorrections()->count())->toBe(0)
        ->and(AuditEvent::query()->where('action', AcceptClassPrice::AUDIT)->sole()->subject_id)->toBe($march->id)
        // Again: the same acceptance, not a second.
        ->and(app(AcceptClassPrice::class)->handle($march, 'Again')->id)->toBe($accepted->id)
        // A charge priced for its class now has nothing to accept.
        ->and(refusedWith(fn () => app(AcceptClassPrice::class)->handle(naChargeInSix($sixA), 'No')))->toBe('charge|fees.class_price.same_class')
        ->and(refusedWith(fn () => app(AcceptClassPrice::class)->handle($march, ' ')))->toBe('reason|fees.class_price.reason_required');

    // Back in V: March is V's price again, so nothing to correct.
    app(ChangeClass::class)->handle(Enrolment::query()->findOrFail($pema->id), $section);
    expect(Worklist::classCorrections()->count())->toBe(0);
});

it('lists a leaver to settle and a re-admitted student to re-issue', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    // Nu. 1,000 off every month (approved), then March to November charged in November, unpaid.
    FeeConcessions::approve($school, FeeConcessions::propose($pema, null, 1_000), $principal, $accountant);
    FeeDues::generate($pema, '2026-11-01');
    $fe = FeeEnrolment::query()->sole();
    expect(Worklist::leavers())->toBe([]);

    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-04-30'], Student::query()->findOrFail($pema->student_id));
    expect(Worklist::leavers())->toBe([$fe->id]);
    $page = naPage('leavers')->assertSee('Pema')->assertSee(__('fees.attention.tabs.leavers', ['count' => 1]));
    $page->call('runRowAction', 'settle', $fe->id, 'Left at the end of April');
    $page->assertHasNoErrors();
    $page->assertSee(trans_choice('fees.attention.settled', 7, ['count' => 7]));
    expect(Worklist::leavers())->toBe([])
        ->and(app(PartyBalances::class)->balance('fees.receivable', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 26,000.00');

    // Back on 3 August: August to November are offered again; May to July stay cancelled.
    app(ReadmitStudent::class)->handle(Student::query()->findOrFail($pema->student_id), naSection($pema), CarbonImmutable::parse('2026-08-03'));
    expect(naReadmitted())->toBe([$fe->id => ['2026-08-01', '2026-05-01']]);
    naPage('readmitted')->assertSee('Pema')->assertSee('August 2026')->assertSee('May 2026 to July 2026');
});

it('re-issues cancelled months from the return month', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    FeeConcessions::approve($school, FeeConcessions::propose($pema, null, 1_000), $principal, $accountant);
    FeeDues::generate($pema, '2026-11-01');
    $fe = FeeEnrolment::query()->sole();
    $student = Student::query()->findOrFail($pema->student_id);
    $sectionOf = naSection($pema);
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-04-30'], $student);
    app(SettleLeaver::class)->handle($fe, 'Left at the end of April');
    app(ReadmitStudent::class)->handle($student->refresh(), $sectionOf, CarbonImmutable::parse('2026-08-03'));

    $page = naPage('readmitted');
    $page->call('runRowAction', 'reissue', $fe->id, 'Back from 3 August');
    $page->assertHasNoErrors();
    $page->assertSee(trans_choice('fees.attention.reissued', 4, ['count' => 4, 'month' => 'August 2026']));

    // August to November owe Nu. 13,000 each again (the concession given back); May to July stay cancelled.
    $owed = [];
    foreach (FeeCharge::query()->orderBy('covers_from')->get() as $charge) {
        $owed[$charge->covers_from?->format('Y-m') ?? ''] = Outstanding::ofCharge($charge)->format();
    }
    expect($owed)->toBe([
        '2026-03' => 'Nu. 13,000.00', '2026-04' => 'Nu. 13,000.00', '2026-05' => 'Nu. 0.00', '2026-06' => 'Nu. 0.00', '2026-07' => 'Nu. 0.00',
        '2026-08' => 'Nu. 13,000.00', '2026-09' => 'Nu. 13,000.00', '2026-10' => 'Nu. 13,000.00', '2026-11' => 'Nu. 13,000.00',
    ])
        ->and(app(PartyBalances::class)->balance('fees.receivable', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 78,000.00')
        ->and(Worklist::readmitted())->toBe([])
        ->and(AuditEvent::query()->where('action', ReissueCancelledMonths::AUDIT)->sole()->after)->toEqualCanonicalizing(['from_month' => '2026-08-01', 'reversed' => 4, 'away' => 0]);

    // A second re-issue finds nothing (read under the locks), and one before the return finds May to July.
    expect(refusedWith(fn () => app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-08-01'), 'Again')))->toBe('from_month|fees.reissue.nothing')
        ->and(refusedWith(fn () => app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-08-02'), 'Again')))->toBe('from_month|fees.reissue.month_invalid')
        ->and(refusedWith(fn () => app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-05-01'), ' ')))->toBe('reason|fees.reissue.reason_required')
        ->and(FeeChargeAdjustment::query()->where('kind', AdjustmentKind::Cancellation)->whereNull('reverses_adjustment_id')->count())->toBe(7);
});

it('refuses to re-issue for a student who is not back', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-11-01');
    $fe = FeeEnrolment::query()->sole();
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-04-30'], Student::query()->findOrFail($pema->student_id));
    app(SettleLeaver::class)->handle($fe, 'Left');

    expect(refusedWith(fn () => app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-05-01'), 'Back')))->toBe('enrolment|fees.reissue.not_active');
});

it('lists enrolments on the default plan with a link to set one', function (): void {
    ['section' => $section] = FeeDues::school();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeEnrolments::ensure($karma);
    expect(Worklist::defaultPlans()->orderBy('id')->pluck('id')->all())->toEqualCanonicalizing([$pema->id, $karma->id]);
    naPage('plan')->assertSee('Pema')->assertSee('Karma')->assertSee(__('fees.attention.set_plan_link'))
        ->assertSeeHtml('section='.$section->id);

    app(SetFeePlan::class)->handle($pema, FeePlan::Monthly, CarbonImmutable::parse('2026-03-01'));
    expect(Worklist::defaultPlans()->pluck('id')->all())->toBe([$karma->id]);
});

it('applies advance for one student, and for all listed one after another', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema, 'section' => $section] = FeePayments::school();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    FeeDues::generate($karma, '2026-03-01');
    $payment = FeePayments::record([[$pema->student_id, 28_000], [$karma->student_id, 28_000]]);
    $refunds = array_map(fn ($line) => FeeRefunds::request($line, 14_000), $payment->lines()->orderBy('id')->get()->all());
    FeeDues::generate($pema, '2026-04-01');
    FeeDues::generate($karma, '2026-04-01');
    foreach ($refunds as $refund) {
        FeeConcessions::decideAs($school, $principal, $accountant, fn () => app(RejectRefund::class)->handle($refund, 'Keep it for April'));
    }
    $ids = [$pema->student_id, $karma->student_id];
    sort($ids);
    expect(array_keys(Worklist::advance()))->toBe($ids);

    naPage('advance')->assertSee('Nu. 14,000.00')->call('runRowAction', 'apply', $pema->student_id)->assertHasNoErrors();
    expect(array_keys(Worklist::advance()))->toBe([$karma->student_id]);

    naPage('advance')->call('applyAllAdvance')->assertSee(trans_choice('fees.attention.advance_applied', 1, ['count' => 1]));
    expect(Worklist::advance())->toBe([])
        ->and(Outstanding::advancePerStudent())->toBe([]);
});

it('is the accountant\'s: refused to anyone without fees.charge.adjust', function (): void {
    ['school' => $school, 'pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-03-01');
    naPage('leavers')->assertOk();

    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Facilitator));
    naPage('advance')->call('applyAllAdvance')->assertForbidden();
    expect(fn () => app(ReissueCancelledMonths::class)->handle(FeeEnrolment::query()->sole(), CarbonImmutable::parse('2026-05-01'), 'Back'))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(AcceptClassPrice::class)->handle(FeeCharge::query()->sole(), 'No'))->toThrow(AuthorizationException::class);
    http()->get(route('fees.attention', ['school' => $school]))->assertForbidden();
});

/** $pema leaves on $leftOn, is settled (each request approved), and comes back on $back into her first section. */
function naLeaveAndReturn(Enrolment $pema, string $leftOn, string $back, School $school, User $principal, User $accountant): FeeEnrolment
{
    $fe = FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole();
    $student = Student::query()->findOrFail($pema->student_id);
    $section = naSection($pema);
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => $leftOn], $student);
    app(SettleLeaver::class)->handle($fe, 'Left');
    foreach (FeeAdjustmentRequest::query()->where('status', 'submitted')->get() as $request) {
        FeeCancellations::approve($school, $request, $principal, $accountant);
    }
    app(ReadmitStudent::class)->handle($student->refresh(), $section, CarbonImmutable::parse($back));

    return $fe;
}

/**
 * The worklist's re-admitted rows as [back, months away from] (null: none away), by fee enrolment.
 *
 * @return array<string, array{string, string|null}>
 */
function naReadmitted(): array
{
    return array_map(fn (array $m): array => [$m['back']->toDateString(), $m['away']?->toDateString()], Worklist::readmitted());
}

it('re-issues a half-year from the return month and keeps the months away cancelled (review I4)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    Carbon::setTestNow('2026-10-20 10:00:00');
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    Carbon::setTestNow('2026-11-15 10:00:00');
    // Left on 10 April, unpaid: May to August and the second half-year cancelled. Back on 6 July.
    $fe = naLeaveAndReturn($pema, '2026-04-10', '2026-07-06', $school, $principal, $accountant);
    expect(naReadmitted())->toBe([$fe->id => ['2026-07-01', '2026-05-01']]);

    expect(app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-07-01'), 'Back from 6 July'))->toBe(2);
    // The first half-year owes March, April, July and August (Nu. 56,000): May and June stay cancelled, by amount, marked
    // as months away. The second half-year is charged whole again.
    $away = FeeChargeAdjustment::query()->whereNotNull('leaving_to')->sole();
    expect([$away->amount->format(), $away->leaving_from?->toDateString(), $away->leaving_to?->toDateString()])->toBe(['Nu. 28,000.00', '2026-05-01', '2026-06-01'])
        ->and(app(PartyBalances::class)->balance('fees.receivable', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 140,000.00')
        // Nothing is left to re-issue: the months away are never offered again.
        ->and(naReadmitted())->toBe([])
        ->and(refusedWith(fn () => app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-07-01'), 'Again')))->toBe('from_month|fees.reissue.nothing');
});

it('does not list an active student whose months were cancelled by hand (review I1)', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    // Half-yearly set today: issued today, so cancelled at once from July, by hand.
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    app(CancelCharge::class)->handle(FeeCancellations::chargeFor($pema, '2026-03-01'), null, CarbonImmutable::parse('2026-07-01'), 'Moves to a cheaper plan');

    expect(Worklist::readmitted())->toBe([]);
});

it('keeps the months from the return after a section change, and finds a return the day after leaving (review I1)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-11-01');
    $fe = naLeaveAndReturn($pema, '2026-04-30', '2026-08-03', $school, $principal, $accountant);
    // A section change after the return starts a placement too, contiguous with the one before: not a return.
    $b = sectionIn(AcademicYear::query()->sole(), SchoolClass::query()->where('name', 'V')->sole(), 'B');
    app(ChangeSection::class)->handle(Enrolment::query()->findOrFail($pema->id), $b, CarbonImmutable::parse('2026-10-15'));

    expect(naReadmitted())->toBe([$fe->id => ['2026-08-01', '2026-05-01']]);
    app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-08-01'), 'Back from 3 August');
    expect(app(PartyBalances::class)->balance('fees.receivable', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 84,000.00');
});

it('finds a return the day after leaving', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-11-01');
    $fe = naLeaveAndReturn($pema, '2026-04-30', '2026-05-01', $school, $principal, $accountant);

    expect(naReadmitted())->toBe([$fe->id => ['2026-05-01', null]]);
});

it('re-issues an ad hoc charge\'s cover and a half-year cancelled in part before (review I3)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    // Half-yearly set today (issued today), Nu. 14,000 of the first half-year cancelled by hand; and the bus for
    // June to August, Nu. 6,000, added by hand.
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    $half = FeeCancellations::chargeFor($pema, '2026-03-01');
    app(CancelCharge::class)->handle($half, Money::ngultrum(14_000), null, 'Overcharged');
    $bus = app(AddAdHocCharge::class)->handle($pema->student_id, $pema->id, FeeDues::head('TUI')->id, Money::ngultrum(6_000), CarbonImmutable::parse('2026-11-30'), 'Bus, June to August', CarbonImmutable::parse('2026-06-01'), CarbonImmutable::parse('2026-08-31'));

    $fe = naLeaveAndReturn($pema, '2026-04-10', '2026-07-06', $school, $principal, $accountant);
    expect(naReadmitted())->toBe([$fe->id => ['2026-07-01', '2026-05-01']]);
    app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-07-01'), 'Back from 6 July');

    // The half-year: Nu. 84,000 less the Nu. 14,000 by hand and May and June away (Nu. 28,000). The bus: July and
    // August (Nu. 4,000). The second half-year whole.
    expect(Outstanding::ofCharge($half)->format())->toBe('Nu. 42,000.00')
        ->and(Outstanding::ofCharge($bus)->format())->toBe('Nu. 4,000.00')
        ->and(app(PartyBalances::class)->balance('fees.receivable', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 130,000.00');
});

it('re-issues the months away within what the settlement took after a cancellation by hand larger than the months after the return (L3 fix, money property seed 18)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    // Half-yearly, March to August (Nu. 84,000), Nu. 30,000 of it cancelled by hand: more than July and August.
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    $half = FeeCancellations::chargeFor($pema, '2026-03-01');
    app(CancelCharge::class)->handle($half, Money::ngultrum(30_000), null, 'Overcharged');

    // Left on 10 April: the settlement counts the Nu. 30,000 against the later months, so it cancels Nu. 26,000
    // (May to August less it). Back on 6 July: May and June (Nu. 28,000 gross) are cancelled again only as far as
    // the settlement took them, Nu. 26,000, never more than it reversed.
    $fe = naLeaveAndReturn($pema, '2026-04-10', '2026-07-06', $school, $principal, $accountant);
    expect(app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-07-01'), 'Back from 6 July'))->toBe(2);

    $away = FeeChargeAdjustment::query()->whereNotNull('leaving_to')->where('fee_charge_id', $half->id)->sole();
    expect($away->amount->format())->toBe('Nu. 26,000.00')
        ->and(Outstanding::ofCharge($half)->format())->toBe('Nu. 28,000.00')
        ->and(app(PartyBalances::class)->balance('fees.receivable', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 112,000.00')
        ->and(naReadmitted())->toBe([]);
});

it('re-issues no more than it reversed when the month at the settlement\'s mark was paid in part (L3 re-review m3)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    // Half-yearly, March to August (Nu. 84,000), Nu. 30,000 cancelled by hand, Nu. 35,000 paid: March, April and
    // Nu. 7,000 of May. The settlement (left 10 April) takes what is owed from May on, Nu. 19,000, marked from May.
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    $half = FeeCancellations::chargeFor($pema, '2026-03-01');
    app(CancelCharge::class)->handle($half, Money::ngultrum(30_000), null, 'Overcharged');
    FeePayments::record([[$pema->student_id, 35_000]]);
    $fe = naLeaveAndReturn($pema, '2026-04-10', '2026-07-06', $school, $principal, $accountant);
    $reversed = FeeChargeAdjustment::query()->where('fee_charge_id', $half->id)->whereNotNull('leaving_from')->sole()->amount;

    // Back in July: May and June (Nu. 28,000 gross; Nu. 26,000 by the settlement's rule) are cancelled again only as
    // far as what is owed allows, Nu. 19,000: no more than was reversed, and nothing paid is released.
    app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-07-01'), 'Back from 6 July');
    $away = FeeChargeAdjustment::query()->whereNotNull('leaving_to')->where('fee_charge_id', $half->id)->sole();
    expect($reversed->format())->toBe('Nu. 19,000.00')
        ->and($away->amount->format())->toBe('Nu. 19,000.00')
        ->and($away->amount->compare($reversed))->toBeLessThanOrEqual(0)
        ->and(Outstanding::ofCharge($half)->format())->toBe('Nu. 0.00');
});

/**
 * Money property seed 252, through the real Actions: a half-year March to August (Nu. 84,000), Nu. 30,000 cancelled
 * by hand (no months named), Nu. 35,000 paid, left on 10 April; the settlement takes what is owed, Nu. 19,000 marked
 * from May, and the principal approves it. Then $between runs (the student away), and she comes back on 6 July.
 *
 * @return array{fe: FeeEnrolment, half: FeeCharge, payment: FeePayment, reversed: Money, pema: Enrolment}
 */
function naSeed252(Closure $between): array
{
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    $half = FeeCancellations::chargeFor($pema, '2026-03-01');
    app(CancelCharge::class)->handle($half, Money::ngultrum(30_000), null, 'Overcharged');
    $payment = FeePayments::record([[$pema->student_id, 35_000]]);
    $fe = FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole();
    $student = Student::query()->findOrFail($pema->student_id);
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-04-10'], $student);
    app(SettleLeaver::class)->handle($fe, 'Left');
    foreach (FeeAdjustmentRequest::query()->where('status', 'submitted')->get() as $request) {
        FeeCancellations::approve($school, $request, $principal, $accountant);
    }
    $reversed = FeeChargeAdjustment::query()->where('fee_charge_id', $half->id)->whereNotNull('leaving_from')->sole()->amount;
    $between($half, $payment, $accountant);
    app(ReadmitStudent::class)->handle($student->refresh(), naSection($pema), CarbonImmutable::parse('2026-07-06'));

    return ['fe' => $fe, 'half' => $half, 'payment' => $payment, 'reversed' => $reversed, 'pema' => $pema];
}

/** Before the return the seed 252 payment is voided, or its allocation released to advance: nothing is paid on the half-year now. */
function naTakeBack(string $how): Closure
{
    return function (FeeCharge $half, FeePayment $payment) use ($how): void {
        if ($how === 'void') {
            app(VoidPayment::class)->handle($payment, 'The transfer was reversed');
        } else {
            app(ReleaseAllocation::class)->handle(FeeAllocation::query()->where('fee_charge_id', $half->id)->sole(), 'Moved to advance');
        }
    };
}

it('re-issues no more than the settlement took after the money paid then was taken back before the return (money property seed 252)', function (string $how): void {
    ['fe' => $fe, 'half' => $half, 'reversed' => $reversed] = naSeed252(naTakeBack($how));

    // Back in July: May and June would price at Nu. 26,000 now nothing is paid, but the re-issue reversed only the Nu.
    // 19,000 the principal approved, and cancels no more than that (the second half-year's mark is reversed too). The
    // half-year owes the rest: Nu. 35,000.
    expect(app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-07-01'), 'Back from 6 July'))->toBe(2);
    $away = FeeChargeAdjustment::query()->whereNotNull('leaving_to')->where('fee_charge_id', $half->id)->sole();
    expect($reversed->format())->toBe('Nu. 19,000.00')
        ->and([$away->amount->format(), $away->leaving_from?->toDateString(), $away->leaving_to?->toDateString()])->toBe(['Nu. 19,000.00', '2026-05-01', '2026-06-01'])
        ->and(Outstanding::ofCharge($half)->format())->toBe('Nu. 35,000.00')
        ->and(naReadmitted())->toBe([]);
})->with(['void', 'release']);

it('offers nothing on the Away list for the months the seed 252 re-issue dealt with: the half-year owes Nu. 35,000, as before the return (owner decision D1, option C)', function (string $how): void {
    ['fe' => $fe, 'half' => $half] = naSeed252(naTakeBack($how));
    app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-07-01'), 'Back from 6 July');

    // The re-issue counted the Nu. 30,000 hand cancellation against the later months (L3) and left Nu. 7,000 of May
    // and June owed (ruling M1). The owner chose C: the Away list offers nothing for months a re-issue dealt with, so
    // she is not listed, her overdue reminders are not held, the close of April (she left that month) is not held for
    // her (D1 review M2), and no fees once paid can turn into credit.
    expect(naAway())->toBe([])
        ->and(Worklist::awaitingSettlement())->toBe([])
        ->and(naAwayCheckPasses('2026-04-01'))->toBeTrue();

    // Settle the months away (asked anyway) cancels nothing and asks no one.
    expect(app(SettleAwayMonths::class)->handle($fe, 'Away May and June'))->toBe(0)
        ->and(FeeAdjustmentRequest::query()->where('status', 'submitted')->exists())->toBeFalse();
    $marks = FeeChargeAdjustment::query()->where('fee_charge_id', $half->id)->whereNotNull('leaving_to')->get();
    expect($marks->map(fn (FeeChargeAdjustment $m): array => [$m->amount->format(), $m->leaving_from?->toDateString(), $m->leaving_to?->toDateString()])->all())
        ->toBe([['Nu. 19,000.00', '2026-05-01', '2026-06-01']])
        ->and(Outstanding::ofCharge($half)->format())->toBe('Nu. 35,000.00');

    // Accounts can still cancel more by hand (design 6.3 decides whether the principal approves it).
    app(CancelCharge::class)->handle($half, Money::ngultrum(7_000), null, 'Away May and June, agreed with the family');
    expect(Outstanding::ofCharge($half)->format())->toBe('Nu. 28,000.00');
})->with(['void', 'release']);

/**
 * The D1 review's worked example (I1), through the real Actions: a half-year March to August (Nu. 84,000), Nu. 70,000
 * paid (March to July), left on 30 April; the settlement takes August only (Nu. 14,000, marked from August), approved
 * by the principal. Then $between runs (the student away), and she comes back on 6 July and (with $reissue) is
 * re-issued from July.
 *
 * @return array{fe: FeeEnrolment, half: FeeCharge, pema: Enrolment}
 */
function naPaidToJuly(Closure $between, bool $reissue = true): array
{
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    $half = FeeCancellations::chargeFor($pema, '2026-03-01');
    $payment = FeePayments::record([[$pema->student_id, 70_000]]);
    $fe = FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole();
    $student = Student::query()->findOrFail($pema->student_id);
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-04-30'], $student);
    app(SettleLeaver::class)->handle($fe, 'Left');
    foreach (FeeAdjustmentRequest::query()->where('status', 'submitted')->get() as $request) {
        FeeCancellations::approve($school, $request, $principal, $accountant);
    }
    $mark = FeeChargeAdjustment::query()->where('fee_charge_id', $half->id)->whereNotNull('leaving_from')->sole();
    expect([$mark->amount->format(), $mark->leaving_from?->toDateString()])->toBe(['Nu. 14,000.00', '2026-08-01']);
    $between($half, $payment, $accountant);
    app(ReadmitStudent::class)->handle($student->refresh(), naSection($pema), CarbonImmutable::parse('2026-07-06'));
    if ($reissue) {
        app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-07-01'), 'Back from 6 July');
    }

    return ['fe' => $fe, 'half' => $half, 'pema' => $pema];
}

/** Whether the fees.away_waiting close check passes for $month. */
function naAwayCheckPasses(string $month): bool
{
    $checks = array_values(array_filter(app(FeesCloseChecks::class)->forMonth(CarbonImmutable::parse($month)), fn (CloseCheckResult $r): bool => $r->name === FeesCloseChecks::AWAY_WAITING));

    return $checks[0]->passed;
}

it('offers nothing on the Away list after a re-issue that cancelled no months away, the settlement having begun after the return (D1 review I1)', function (string $how): void {
    ['fe' => $fe, 'half' => $half] = naPaidToJuly(naTakeBack($how));
    $enrolment = Enrolment::query()->findOrFail($fe->enrolment_id);
    $awayCharges = fn (string $back): array => LeaverCharges::awayCharges($enrolment, CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse($back))->pluck('id')->all();

    // The settlement began in August, after the return in July: the re-issue reversed it and wrote no months away.
    // May and June were paid when she left; that payment is gone from the charge now, but the re-issue dealt with the
    // gap: the Away list offers nothing, so the Nu. 70,000 moved to advance (release) never turns into credit.
    expect(FeeChargeAdjustment::query()->where('fee_charge_id', $half->id)->whereNotNull('leaving_to')->exists())->toBeFalse()
        ->and(Outstanding::ofCharge($half)->format())->toBe('Nu. 84,000.00')
        ->and(naAway())->toBe([])
        ->and(Worklist::awaitingSettlement())->toBe([])
        ->and(naAwayCheckPasses('2026-04-01'))->toBeTrue()
        ->and(app(SettleAwayMonths::class)->handle($fe, 'Away May and June'))->toBe(0)
        ->and(Outstanding::ofCharge($half)->format())->toBe('Nu. 84,000.00')
        // The re-issue's own record says so (D1 review M1), for that return only: not for one in August.
        ->and(FeeChargeReissue::query()->where('fee_charge_id', $half->id)->sole()->back_month->toDateString())->toBe('2026-07-01')
        ->and($awayCharges('2026-07-01'))->toBe([])
        ->and($awayCharges('2026-08-01'))->toBe([$half->id]);
})->with(['void', 'release']);

it('offers nothing on the Away list after a re-issue whose cancel of the months away came to nothing (D1 review I1)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    $approve = function () use ($school, $principal, $accountant): void {
        foreach (FeeAdjustmentRequest::query()->where('status', 'submitted')->get() as $request) {
            FeeCancellations::approve($school, $request, $principal, $accountant);
        }
    };
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    $half = FeeCancellations::chargeFor($pema, '2026-03-01');
    // Nu. 30,000 cancelled by hand (no months); left on 30 April, the settlement takes Nu. 26,000 from May; then Nu.
    // 26,000 more by hand. Back in July: the hand cancellations, Nu. 56,000, count against the months from May, so
    // the re-issue has nothing left to cancel again for May and June.
    app(CancelCharge::class)->handle($half, Money::ngultrum(30_000), null, 'Overcharged');
    $approve();
    $fe = FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole();
    $student = Student::query()->findOrFail($pema->student_id);
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-04-30'], $student);
    app(SettleLeaver::class)->handle($fe, 'Left');
    $approve();
    expect(FeeChargeAdjustment::query()->where('fee_charge_id', $half->id)->whereNotNull('leaving_from')->sole()->amount->format())->toBe('Nu. 26,000.00');
    app(CancelCharge::class)->handle($half, Money::ngultrum(26_000), null, 'Agreed with the family');
    $approve();
    app(ReadmitStudent::class)->handle($student->refresh(), naSection($pema), CarbonImmutable::parse('2026-07-06'));
    expect(app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-07-01'), 'Back from 6 July'))->toBe(2);

    expect(FeeChargeAdjustment::query()->where('fee_charge_id', $half->id)->whereNotNull('leaving_to')->exists())->toBeFalse()
        ->and(Outstanding::ofCharge($half)->format())->toBe('Nu. 28,000.00')
        ->and(naAway())->toBe([])
        ->and(app(SettleAwayMonths::class)->handle($fe, 'Away May and June'))->toBe(0)
        ->and(Outstanding::ofCharge($half)->format())->toBe('Nu. 28,000.00');
});

it('settles nothing for a gap whose return still waits for its re-issue, keeps her listed saying so and holds the close; the re-issue then leaves no fees once paid as credit (phase review I1)', function (string $how): void {
    ['fe' => $fe, 'half' => $half] = naPaidToJuly(naTakeBack($how), reissue: false);

    // Released, the Nu. 70,000 is still held in advance and counts as paid (F1): May and June are not offered at all.
    if ($how === 'release') {
        expect(naAway())->toBe([])
            ->and(app(SettleAwayMonths::class)->handle($fe, 'Away May and June'))->toBe(0)
            ->and(Outstanding::ofCharge($half)->format())->toBe('Nu. 70,000.00');
        app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-07-01'), 'Back from 6 July');
        expect(Outstanding::ofCharge($half)->format())->toBe('Nu. 84,000.00')
            ->and(naAway())->toBe([]);

        return;
    }

    // Voided, before the re-issue, the August mark is still to be reversed: Settle the months away would cancel May and
    // June (Nu. 28,000) before the re-issue charges August again. So it does nothing for that gap; she stays listed,
    // the row says to re-issue first, and April's close is held.
    expect(naAway())->toBe([$fe->id => [['2026-04-30', '2026-05-01', '2026-07-01']]])
        ->and(Worklist::away()[$fe->id][0]['reissue_first'])->toBeTrue()
        ->and(naAwayCheckPasses('2026-04-01'))->toBeFalse()
        ->and(app(SettleAwayMonths::class)->handle($fe, 'Away May and June'))->toBe(0)
        ->and(FeeAdjustmentRequest::query()->where('status', 'submitted')->exists())->toBeFalse()
        ->and(FeeChargeAdjustment::query()->where('fee_charge_id', $half->id)->whereNotNull('leaving_to')->exists())->toBeFalse()
        ->and(Outstanding::ofCharge($half)->format())->toBe('Nu. 70,000.00');
    naPage('away')->assertSee(__('fees.attention.reissue_first'))->assertDontSee(__('fees.attention.settle_away'));

    // Re-issued: the half-year owes all of it again, Nu. 84,000, at least what was paid; nothing is listed or held.
    app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-07-01'), 'Back from 6 July');
    expect(Outstanding::ofCharge($half)->format())->toBe('Nu. 84,000.00')
        ->and(naAway())->toBe([])
        ->and(naAwayCheckPasses('2026-04-01'))->toBeTrue();
})->with(['void', 'release']);

it('lets the months away be settled when she left again before the re-issue, so the close is not held with no way out (wave F2)', function (): void {
    ['fe' => $fe, 'half' => $half, 'pema' => $pema] = naPaidToJuly(naTakeBack('void'), reissue: false);
    // She leaves again on 30 September before accounts re-issue July: no re-issue can run for a student not back.
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-09-30'], Student::query()->findOrFail($pema->student_id));

    expect(Worklist::away()[$fe->id][0]['reissue_first'])->toBeFalse()
        ->and(app(SettleAwayMonths::class)->handle($fe, 'Away May and June'))->toBe(1);
    // The payment was voided, so nothing paid is cancelled into credit; what is left owes March, April and July.
    expect(Outstanding::ofCharge($half)->format())->toBe('Nu. 42,000.00');
});

it('offers nothing for a month away paid when the re-issue ran and released after it, but offers it once voided (re-review N2, wave F3)', function (string $how): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-11-01');
    // Monthly, March to June paid (Nu. 56,000); left on 30 April: May and June are paid, so the settlement cancels
    // July on and leaves them unmarked. Back on 6 July and re-issued.
    $payment = FeePayments::record([[$pema->student_id, 56_000]]);
    $fe = naLeaveAndReturn($pema, '2026-04-30', '2026-07-06', $school, $principal, $accountant);
    app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-07-01'), 'Back from 6 July');
    $may = naTuition($pema, '2026-05-01');
    expect(FeeChargeAdjustment::query()->where('fee_charge_id', $may->id)->exists())->toBeFalse();
    if ($how === 'void') {
        // Voided after the re-issue (a bounced transfer), the money is gone: May is owed and offered again, as a month
        // away, with no credit to fear (re-review wave F3: nothing recorded at the re-issue hides it).
        app(VoidPayment::class)->handle($payment, 'The transfer was reversed');
        expect(naAway())->toBe([$fe->id => [['2026-04-30', '2026-05-01', '2026-07-01']]]);

        return;
    }

    // May's payment is moved to advance after the re-issue: the Nu. 14,000 is still held and counts as paid (F1), so
    // the Away list does not offer May, and it never turns into credit.
    app(ReleaseAllocation::class)->handle(FeeAllocation::query()->where('fee_charge_id', $may->id)->sole(), 'Moved to advance');
    expect(naAway())->toBe([])
        ->and(app(SettleAwayMonths::class)->handle($fe, 'Away May and June'))->toBe(0)
        ->and(Outstanding::ofCharge($may)->format())->toBe('Nu. 14,000.00');
})->with(['void', 'release']);

it('records the re-issue per charge: another student back the same month is still listed and holds the close (re-review N1)', function (): void {
    ['fe' => $fe, 'pema' => $pema] = naPaidToJuly(naTakeBack('release'));
    $karma = FeeEnrolments::enrol(naSection($pema), 'Karma');
    FeeDues::generate($karma, '2026-11-01');
    $theirs = naBackUnsettled($karma, '2026-04-30', '2026-07-06');

    // Pema's charge is recorded for the July return; Karma's May and June are not, and still wait to be settled.
    expect(FeeChargeReissue::query()->count())->toBeGreaterThan(0)
        ->and(naAway())->toBe([$theirs->id => [['2026-04-30', '2026-05-01', '2026-07-01']]])
        ->and(naAwayCheckPasses('2026-04-01'))->toBeFalse();
});

it('offers the rest of the months away again once the payment that held them is voided, after Settle the months away (owner decision D1: only a re-issue\'s record stops the offer)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    $half = naTuition($pema, '2026-03-01');
    // March to August, Nu. 84,000, Nu. 70,000 paid: away May and June, only Nu. 14,000 fits what is owed.
    $payment = FeePayments::record([[$pema->student_id, 70_000]]);
    $fe = naBackUnsettled($pema, '2026-04-30', '2026-07-01');
    expect(app(SettleAwayMonths::class)->handle($fe, 'Away May and June'))->toBe(1);
    // Part paid: the cancellation waits for the principal, who approves it (D1 review M5: the approved mark keeps the
    // day she left, as the request asked).
    $request = FeeAdjustmentRequest::query()->where('status', 'submitted')->sole();
    FeeCancellations::approve($school, $request, $principal, $accountant);
    expect($request->refresh()->status->value)->toBe('approved')
        ->and(FeeChargeAdjustment::query()->where('fee_charge_id', $half->id)->whereNotNull('leaving_to')->sole()->left_on?->toDateString())->toBe('2026-04-30')
        ->and(naAway())->toBe([]);

    // The payment is voided: the rest of May and June's share is owed again and offered, since that mark is Settle the
    // months away's (it keeps the day she left), not a re-issue's.
    app(VoidPayment::class)->handle($payment, 'The transfer was reversed');
    expect(naAway())->toBe([$fe->id => [['2026-04-30', '2026-05-01', '2026-07-01']]])
        ->and(LeaverSettlement::away($half->id, ChargeFactsReader::facts($half), CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-07-01'))?->amount?->format())->toBe('Nu. 14,000.00');
});

/**
 * Monthly charges, Nu. 56,000 paid (one payment, May among the months it pays), left on 30 April: the settlement
 * cancels what is unpaid after April and leaves May unmarked; $between runs while she is away, then she is back on 6
 * July.
 *
 * @return array{fe: FeeEnrolment, pema: Enrolment, may: FeeCharge}
 */
function naPaidToJune(Closure $between): array
{
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-11-01');
    $payment = FeePayments::record([[$pema->student_id, 56_000]]);
    $may = naTuition($pema, '2026-05-01');
    $fe = FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole();
    $student = Student::query()->findOrFail($pema->student_id);
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-04-30'], $student);
    app(SettleLeaver::class)->handle($fe, 'Left');
    foreach (FeeAdjustmentRequest::query()->where('status', 'submitted')->get() as $request) {
        FeeCancellations::approve($school, $request, $principal, $accountant);
    }
    $between($may, $payment);
    app(ReadmitStudent::class)->handle($student->refresh(), naSection($pema), CarbonImmutable::parse('2026-07-06'));

    return ['fe' => $fe, 'pema' => $pema, 'may' => $may];
}

it('never offers a month away paid when she left whose payment was released before the re-issue; voided, it is offered (F1)', function (string $how): void {
    ['fe' => $fe, 'may' => $may] = naPaidToJune(function (FeeCharge $may, FeePayment $payment) use ($how): void {
        if ($how === 'void') {
            app(VoidPayment::class)->handle($payment, 'The transfer was reversed');
        } else {
            app(ReleaseAllocation::class)->handle(FeeAllocation::query()->where('fee_charge_id', $may->id)->sole(), 'Moved to advance');
        }
    });
    app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-07-01'), 'Back from 6 July');

    if ($how === 'release') {
        // The Nu. 14,000 paid for May is held in advance: cancelling May would leave it as credit, so nothing is offered.
        expect(naAway())->toBe([])
            ->and(app(SettleAwayMonths::class)->handle($fe, 'Away May and June'))->toBe(0)
            ->and(Outstanding::ofCharge($may)->format())->toBe('Nu. 14,000.00');
    } else {
        // Voided, the money is gone: May is owed and offered, and settling it leaves no credit.
        expect(naAway())->toBe([$fe->id => [['2026-04-30', '2026-05-01', '2026-07-01']]])
            ->and(app(SettleAwayMonths::class)->handle($fe, 'Away May and June'))->toBe(1)
            ->and(Outstanding::ofCharge($may)->format())->toBe('Nu. 0.00');
    }
})->with(['void', 'release']);

it('never offers a charge made after the re-issue for months away once its payment is released (F1)', function (): void {
    ['fe' => $fe, 'pema' => $pema] = naPaidToJune(fn () => null);
    app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-07-01'), 'Back from 6 July');
    // A bus charge for May and June, made after the re-issue, paid, then its payment moved to advance.
    $bus = app(AddAdHocCharge::class)->handle($pema->student_id, $pema->id, FeeDues::head('TUI')->id, Money::ngultrum(6_000), CarbonImmutable::parse('2026-11-30'), 'Bus, May and June', CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-06-30'));
    // Paid with all else owed (the rest held in advance).
    FeePayments::record([[$pema->student_id, 200_000]], on: '2026-11-15', ref: 'MB-2001');
    app(ReleaseAllocation::class)->handle(FeeAllocation::query()->where('fee_charge_id', $bus->id)->sole(), 'Moved to advance');

    expect(naAway())->toBe([])
        ->and(app(SettleAwayMonths::class)->handle($fe, 'Away May and June'))->toBe(0)
        ->and(Outstanding::ofCharge($bus)->format())->toBe('Nu. 6,000.00');
});

it('never offers months away of two returns on a half-year paid in full and released; voided, both are offered (F1)', function (string $how): void {
    ['pema' => $pema] = FeeCancellations::school();
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    $half = naTuition($pema, '2026-03-01');
    $payment = FeePayments::record([[$pema->student_id, 84_000]]);
    // Away in April and in July, never settled; the payment is then taken back.
    $fe = naBackUnsettled($pema, '2026-03-31', '2026-05-04');
    naBackUnsettled($pema, '2026-06-30', '2026-08-03');
    $how === 'void'
        ? app(VoidPayment::class)->handle($payment, 'The transfer was reversed')
        : app(ReleaseAllocation::class)->handle(FeeAllocation::query()->where('fee_charge_id', $half->id)->sole(), 'Moved to advance');

    expect(naAway())->toBe($how === 'void' ? [$fe->id => [['2026-03-31', '2026-04-01', '2026-05-01'], ['2026-06-30', '2026-07-01', '2026-08-01']]] : [])
        ->and(app(SettleAwayMonths::class)->handle($fe, 'Away twice'))->toBe($how === 'void' ? 2 : 0)
        ->and(Outstanding::ofCharge($half)->format())->toBe($how === 'void' ? 'Nu. 56,000.00' : 'Nu. 84,000.00');
})->with(['void', 'release']);

it('never offers months away with no re-issue at all once the payment is released, until that advance is paid back (F1)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    $half = naTuition($pema, '2026-03-01');
    // March to August, Nu. 84,000, Nu. 70,000 paid; away May and June, never settled: Nu. 14,000 settled of them.
    $payment = FeePayments::record([[$pema->student_id, 70_000]]);
    $fe = naBackUnsettled($pema, '2026-04-30', '2026-07-01');
    app(SettleAwayMonths::class)->handle($fe, 'Away May and June');
    FeeCancellations::approve($school, FeeAdjustmentRequest::query()->where('status', 'submitted')->sole(), $principal, $accountant);

    // The payment is moved to advance: the Nu. 70,000 is still held, so the rest of May and June is not offered.
    app(ReleaseAllocation::class)->handle(FeeAllocation::query()->where('fee_charge_id', $half->id)->sole(), 'Moved to advance');
    expect(naAway())->toBe([])
        ->and(app(SettleAwayMonths::class)->handle($fe, 'Again'))->toBe(0);

    // Asked back and approved, the books still hold it: not offered yet. Paid back, nothing is held, so cancelling
    // leaves no credit: offered.
    $refund = FeeRefunds::approve($school, FeeRefunds::request($payment->lines()->sole(), 70_000), $principal, $accountant);
    expect(naAway())->toBe([]);
    FeeRefunds::markPaid($refund);
    expect(naAway())->toBe([$fe->id => [['2026-04-30', '2026-05-01', '2026-07-01']]])
        ->and(LeaverSettlement::away($half->id, ChargeFactsReader::facts($half), CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-07-01'))?->amount?->format())->toBe('Nu. 14,000.00');
});

it('re-issues no more than the settlement took when the hand cancellation was reversed before the return (review-reissue M-b, seed 252\'s second route)', function (): void {
    // No screen reverses a hand cancellation today (only CancelCharge's concessions and a re-issue's marks are
    // reversed), so it is reversed here directly, as a later screen might: the payment stands.
    ['fe' => $fe, 'half' => $half, 'reversed' => $reversed, 'pema' => $pema] = naSeed252(function (FeeCharge $half, FeePayment $payment, User $accountant): void {
        $hand = FeeChargeAdjustment::query()->where('fee_charge_id', $half->id)->where('kind', AdjustmentKind::Cancellation)->whereNull('leaving_from')->sole();
        Transactions::run(fn () => app(ReverseAdjustment::class)->handle($hand, CarbonImmutable::parse('2026-11-15'), 'Cancelled in error', $accountant->id));
    });
    // Before the return: Nu. 84,000 less the settlement's Nu. 19,000 less Nu. 35,000 paid, Nu. 30,000 owed.
    expect(Outstanding::ofCharge($half)->format())->toBe('Nu. 30,000.00');

    // Back in July: with the hand cancellation gone, May and June would price at their whole share, Nu. 28,000, more
    // than the Nu. 19,000 the re-issue reverses; it cancels no more than that. The half-year owes Nu. 30,000 still.
    expect(app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-07-01'), 'Back from 6 July'))->toBe(2);
    $away = FeeChargeAdjustment::query()->whereNotNull('leaving_to')->where('fee_charge_id', $half->id)->sole();
    expect($reversed->format())->toBe('Nu. 19,000.00')
        ->and([$away->amount->format(), $away->leaving_from?->toDateString(), $away->leaving_to?->toDateString()])->toBe(['Nu. 19,000.00', '2026-05-01', '2026-06-01'])
        ->and(Outstanding::ofCharge($half)->format())->toBe('Nu. 30,000.00')
        ->and(Outstanding::ofCharge(FeeCancellations::chargeFor($pema, '2026-09-01'))->format())->toBe('Nu. 84,000.00')
        ->and(naReadmitted())->toBe([])
        // The books: the receivable holds what her charges owe, this half-year's Nu. 30,000 and the second half-year's
        // Nu. 84,000 charged again (ledger:verify after the test ties the subledger to the books).
        ->and(app(PartyBalances::class)->balance('fees.receivable', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 114,000.00');
});

it('answers a second re-issue with nothing to re-issue after the student left and came back twice (L3 fix round 3, money property seed 24)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-11-01');
    // Left on 10 April (May on cancelled), back on 12 April; left again on 10 June (nothing more to cancel: the
    // second settlement leaves no mark), back on 15 June. The return to re-issue from is April, the first one's.
    $fe = naLeaveAndReturn($pema, '2026-04-10', '2026-04-12', $school, $principal, $accountant);
    naLeaveAndReturn(Enrolment::query()->findOrFail($pema->id), '2026-06-10', '2026-06-15', $school, $principal, $accountant);
    expect(naReadmitted())->toBe([$fe->id => ['2026-04-01', null]]);

    app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-04-01'), 'Back from 12 April');
    // The marks it worked the return out from are reversed now: a second click is told there is nothing to re-issue,
    // not that April is not the return.
    expect(refusedWith(fn () => app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-04-01'), 'Again')))->toBe('from_month|fees.reissue.nothing')
        ->and(naReadmitted())->toBe([]);
});

it('refuses each tab\'s row action to a facilitator', function (string $tab, string $action): void {
    ['school' => $school] = FeeCancellations::school();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Facilitator));

    naPage($tab)->call('runRowAction', $action, (string) Str::uuid7(), 'a reason long enough')->assertForbidden();
})->with([
    'settle' => ['leavers', 'settle'],
    'reissue' => ['readmitted', 'reissue'],
    'accept' => ['class', 'accept'],
    'correct' => ['class', 'correct'],
    'apply' => ['advance', 'apply'],
]);

/** $enrolment's tuition charge covering $month. */
function naTuition(Enrolment $enrolment, string $month): FeeCharge
{
    return FeeCharge::query()->where('enrolment_id', $enrolment->id)->where('fee_head_id', FeeDues::head('TUI')->id)->where('covers_from', '<=', $month)->where('covers_to', '>=', $month)->sole();
}

/**
 * FeeDues' school with tuition priced by class (V Nu. 14,000 a month, VI Nu. 16,000), each of $students enrolled in
 * their class from March on the half-yearly plan set today (both half-years issued today), then moved to the other
 * class (O9). Returns the sections and the students' enrolments by first name.
 *
 * @param  array<string, string>  $students  first name => class (V or VI) they were enrolled in
 * @return array{school: School, accountant: User, enrolments: array<string, Enrolment>, sections: array{V: Section, VI: Section, VII: Section}}
 */
function naClassMoved(array $students, ?Closure $before = null): array
{
    ['school' => $school, 'year' => $year, 'section' => $fiveA, 'accountant' => $accountant] = FeeDues::school(publish: false);
    $five = SchoolClass::query()->where('name', 'V')->sole();
    $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
    $seven = SchoolClass::factory()->create(['name' => 'VII', 'position' => 9]);
    $sixA = sectionIn($year, $six, 'A');
    $sevenA = sectionIn($year, $seven, 'A');
    $draft = FeeScheduleVersion::query()->where('academic_year_id', $year->id)->with(['lines', 'terms'])->sole();
    $tui = FeeDues::head('TUI');
    $dev = FeeDues::head('DEV');
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'), [
        ['head_id' => $tui->id, 'class_id' => $five->id, 'amount' => Money::ngultrum(14_000)],
        ['head_id' => $tui->id, 'class_id' => $six->id, 'amount' => Money::ngultrum(16_000)],
        ['head_id' => $tui->id, 'class_id' => $seven->id, 'amount' => Money::ngultrum(18_000)],
        ['head_id' => $dev->id, 'class_id' => $five->id, 'amount' => Money::ngultrum(3_000)],
        ['head_id' => $dev->id, 'class_id' => $six->id, 'amount' => Money::ngultrum(4_000)],
        ['head_id' => $dev->id, 'class_id' => $seven->id, 'amount' => Money::ngultrum(5_000)],
    ], $draft->rates());
    $enrolments = [];
    foreach ($students as $first => $class) {
        $enrolment = FeeEnrolments::enrol($class === 'V' ? $fiveA : $sixA, $first);
        if ($before !== null) {
            $before($enrolment, $school, $accountant);
        }
        app(SetFeePlan::class)->handle($enrolment, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
        app(ChangeClass::class)->handle(Enrolment::query()->findOrFail($enrolment->id), $class === 'V' ? $sixA : $fiveA);
        $enrolments[$first] = $enrolment;
    }

    return ['school' => $school, 'accountant' => $accountant, 'enrolments' => $enrolments, 'sections' => ['V' => $fiveA, 'VI' => $sixA, 'VII' => $sevenA]];
}

it('corrects the price for the months not yet past: a charge for the difference when the class now is dearer (review I7)', function (): void {
    ['enrolments' => ['Pema' => $pema]] = naClassMoved(['Pema' => 'V']);
    $first = naTuition($pema, '2026-03-01');
    $second = naTuition($pema, '2026-09-01');
    expect(Worklist::classCorrections()->where('fee_head_id', FeeDues::head('TUI')->id)->orderBy('covers_from')->pluck('id')->all())->toBe([$first->id, $second->id]);

    // The first half-year is all past (March to August): its price stands.
    expect(refusedWith(fn () => app(CorrectClassPrice::class)->handle($first, 'Moved to VI')))->toBe('charge|fees.class_price.all_past');

    // The second: Nu. 96,000 at VI's price, Nu. 12,000 more; November to February are not yet past (four of six).
    $page = naPage('class');
    $page->call('runRowAction', 'correct', $second->id, 'Was in VI all along');
    $page->assertHasNoErrors();
    $difference = FeeCharge::query()->where('source', 'ad_hoc')->sole();
    expect([$difference->amount->format(), $difference->covers_from?->toDateString(), $difference->covers_to?->toDateString(), $difference->enrolment_id])->toBe(['Nu. 8,000.00', '2026-11-01', '2027-02-28', $pema->id])
        ->and(FeeClassAcceptance::query()->where('fee_charge_id', $second->id)->sole()->corrected)->toBeTrue()
        ->and(Worklist::classCorrections()->where('fee_head_id', FeeDues::head('TUI')->id)->pluck('id')->all())->toBe([$first->id])
        ->and(AuditEvent::query()->where('action', CorrectClassPrice::AUDIT)->sole()->after)->toMatchArray(['difference' => 800_000, 'dearer' => true, 'difference_charge_id' => $difference->id]);
});

it('corrects the price by cancelling the difference when the class now is cheaper, and a rejected cancellation lists it again', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'enrolments' => ['Karma' => $karma, 'Dawa' => $dawa]] = naClassMoved(['Karma' => 'VI', 'Dawa' => 'VI']);
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);

    // Karma's second half-year, unpaid and issued today: Nu. 8,000 cancelled at once.
    $karmaSecond = naTuition($karma, '2026-09-01');
    app(CorrectClassPrice::class)->handle($karmaSecond, 'Was in V all along');
    expect(Outstanding::ofCharge($karmaSecond)->format())->toBe('Nu. 88,000.00')
        ->and(Worklist::classCorrections()->pluck('id')->all())->not->toContain($karmaSecond->id);

    // Dawa's, part paid: the cancellation waits for the principal, and the row with it; rejected, it is listed again.
    FeePayments::record([[$dawa->student_id, 100_000]]);
    $dawaSecond = naTuition($dawa, '2026-09-01');
    $acceptance = app(CorrectClassPrice::class)->handle($dawaSecond, 'Was in V all along');
    $request = FeeAdjustmentRequest::query()->where('fee_charge_id', $dawaSecond->id)->sole();
    expect($acceptance->fee_adjustment_request_id)->toBe($request->id)
        ->and(Worklist::classCorrections()->pluck('id')->all())->not->toContain($dawaSecond->id);
    FeeConcessions::decideAs($school, $principal, $accountant, fn () => app(RejectAdjustmentRequest::class)->handle($request, 'Keep the price'));
    expect(Worklist::classCorrections()->pluck('id')->all())->toContain($dawaSecond->id);
});

it('names the months re-issued and the months away in the re-issue dialog', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    Carbon::setTestNow('2026-10-20 10:00:00');
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    Carbon::setTestNow('2026-11-15 10:00:00');
    $fe = naLeaveAndReturn($pema, '2026-04-10', '2026-07-06', $school, $principal, $accountant);

    naPage('readmitted')->assertSee('July 2026')->call('askRowAction', 'reissue', $fe->id)
        ->assertSee(__('fees.attention.reissue_warning_away', ['month' => 'July 2026', 'away' => MonthLabels::range(CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-06-01'))]));
});

it('names a monthly payer\'s months away in the column and the re-issue dialog, and re-issues only from the return (browser test I2)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    Carbon::setTestNow('2026-12-10 10:00:00');
    FeeDues::generate($pema, '2026-12-01');
    // Left on 30 September, settled (October to December cancelled, a mark each), back on 1 December.
    $fe = naLeaveAndReturn($pema, '2026-09-30', '2026-12-01', $school, $principal, $accountant);
    $away = 'October 2026 to November 2026';

    expect(naReadmitted())->toBe([$fe->id => ['2026-12-01', '2026-10-01']])
        ->and(MonthLabels::range(CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-11-01')))->toBe($away);
    naPage('readmitted')->assertSee($away)->call('askRowAction', 'reissue', $fe->id)
        ->assertSee(__('fees.attention.reissue_warning_away', ['month' => 'December 2026', 'away' => $away]));

    // What a re-issue does is unchanged: only December is reversed (one, said in the singular: M14); October and
    // November stay cancelled.
    naPage('readmitted')->call('runRowAction', 'reissue', $fe->id, 'Back from 1 December')
        ->assertSee('One cancellation from December 2026 reversed.')->assertHasNoErrors();
    $owed = [];
    foreach (FeeCharge::query()->where('covers_from', '>=', '2026-09-01')->orderBy('covers_from')->get() as $charge) {
        $owed[$charge->covers_from?->format('Y-m') ?? ''] = Outstanding::ofCharge($charge)->format();
    }
    expect($owed)->toBe(['2026-09' => 'Nu. 14,000.00', '2026-10' => 'Nu. 0.00', '2026-11' => 'Nu. 0.00', '2026-12' => 'Nu. 14,000.00'])
        ->and(naReadmitted())->toBe([]);
});

it('gives the list of months away waiting to be settled one name on its tab, the home card and the close check (browser test M15)', function (): void {
    $name = 'Months away to settle';

    expect(__('fees.attention.tabs.away', ['count' => 2]))->toBe("{$name} (2)")
        ->and(__('fees.attention.home.away'))->toBe($name)
        ->and(__('ledger.close.check.fees.away_waiting'))->toContain($name)
        ->and(trans_choice('fees.close.away_waiting', 1, ['count' => 1]))->toContain($name)
        ->and(trans_choice('fees.close.away_waiting', 2, ['count' => 2]))->toContain($name);
});

it('names only the latest stay\'s months away for a monthly payer who left and came back twice', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    Carbon::setTestNow('2026-12-10 10:00:00');
    FeeDues::generate($pema, '2026-12-01');
    $fe = naLeaveAndReturn($pema, '2026-04-30', '2026-07-01', $school, $principal, $accountant);
    expect(naReadmitted())->toBe([$fe->id => ['2026-07-01', '2026-05-01']]);
    app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-07-01'), 'Back from 1 July');
    // May and June stay cancelled from the first stay away; the second names only October and November.
    $fe = naLeaveAndReturn($pema, '2026-09-30', '2026-12-01', $school, $principal, $accountant);

    expect(naReadmitted())->toBe([$fe->id => ['2026-12-01', '2026-10-01']]);
});

it('applies all it can and says how many when a refusal stops it (review M1)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema] = FeePayments::school();
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    $payment = FeePayments::record([[$pema->student_id, 28_000]]);
    $refund = FeeRefunds::request($payment->lines()->sole(), 14_000);
    FeeDues::generate($pema, '2026-04-01');
    FeeConcessions::decideAs($school, $principal, $accountant, fn () => app(RejectRefund::class)->handle($refund, 'Keep it'));
    // Today's month closed: the advance cannot be applied today.
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());

    $page = naPage('advance');
    $page->call('applyAllAdvance');
    $page->assertHasErrors('rowAction');
    $page->assertSee(trans_choice('fees.attention.advance_applied', 0, ['count' => 0]));
});

it('corrects again after a rejected correction, then accepts, and a second click returns the correction there is (re-review N1)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'enrolments' => ['Dawa' => $dawa, 'Pema' => $pema]] = naClassMoved(['Dawa' => 'VI', 'Pema' => 'V']);
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    FeePayments::record([[$dawa->student_id, 100_000]]);
    $second = naTuition($dawa, '2026-09-01');
    $reject = function () use ($school, $principal, $accountant, $second): void {
        $request = FeeAdjustmentRequest::query()->where('fee_charge_id', $second->id)->where('status', 'submitted')->sole();
        FeeConcessions::decideAs($school, $principal, $accountant, fn () => app(RejectAdjustmentRequest::class)->handle($request, 'Keep the price'));
    };

    app(CorrectClassPrice::class)->handle($second, 'Was in V');
    $reject();
    app(CorrectClassPrice::class)->handle($second, 'Was in V, asked again');
    $reject();
    app(AcceptClassPrice::class)->handle($second, 'Keep VI\'s price');
    expect(Worklist::classCorrections()->pluck('id')->all())->not->toContain($second->id)
        ->and(FeeClassAcceptance::query()->where('fee_charge_id', $second->id)->count())->toBe(3);

    // A dearer correction clicked twice posts once.
    $pemaSecond = naTuition($pema, '2026-09-01');
    $first = app(CorrectClassPrice::class)->handle($pemaSecond, 'Was in VI');
    expect(app(CorrectClassPrice::class)->handle($pemaSecond, 'Was in VI')->id)->toBe($first->id)
        ->and(FeeCharge::query()->where('source', 'ad_hoc')->count())->toBe(1);
});

it('corrects a once charge by its whole difference (re-review N2, D21)', function (): void {
    ['enrolments' => ['Pema' => $pema]] = naClassMoved(['Pema' => 'V']);
    $development = FeeCharge::query()->where('enrolment_id', $pema->id)->where('fee_head_id', FeeDues::head('DEV')->id)->sole();

    app(CorrectClassPrice::class)->handle($development, 'Was in VI');
    $difference = FeeCharge::query()->where('source', 'ad_hoc')->sole();
    expect([$difference->amount->format(), $difference->covers_from, $difference->fee_head_id])->toBe(['Nu. 1,000.00', null, $development->fee_head_id]);
});

it('applies the student\'s concession to a dearer difference (re-review N4)', function (): void {
    ['enrolments' => ['Pema' => $pema]] = naClassMoved(['Pema' => 'V'], function (Enrolment $enrolment, School $school, User $accountant): void {
        $principal = FeeConcessions::userWith($school, Role::Principal);
        ActsInSchool::signedIn($school, $accountant);
        FeeConcessions::approve($school, FeeConcessions::propose($enrolment, '0.25'), $principal, $accountant);
    });
    $second = naTuition($pema, '2026-09-01');

    app(CorrectClassPrice::class)->handle($second, 'Was in VI');
    // Nu. 8,000 more for November to February, a quarter of it off: Nu. 6,000 owed on it.
    $difference = FeeCharge::query()->where('source', 'ad_hoc')->sole();
    expect([$difference->amount->format(), Outstanding::ofCharge($difference)->format()])->toBe(['Nu. 8,000.00', 'Nu. 6,000.00']);
});

it('nets a correction against the corrections before it, and lists a charge whose correction no longer fits its class (re-review N8)', function (): void {
    ['enrolments' => ['Pema' => $pema, 'Karma' => $karma], 'sections' => $sections] = naClassMoved(['Pema' => 'V', 'Karma' => 'V']);
    $pemaSecond = naTuition($pema, '2026-09-01');
    $karmaSecond = naTuition($karma, '2026-09-01');
    app(CorrectClassPrice::class)->handle($pemaSecond, 'Was in VI');
    app(CorrectClassPrice::class)->handle($karmaSecond, 'Was in VI');

    // Pema moves on to VII: Nu. 16,000 is VII's difference for November to February, Nu. 8,000 of it posted already.
    app(ChangeClass::class)->handle(Enrolment::query()->findOrFail($pema->id), $sections['VII']);
    expect(Worklist::classCorrections()->pluck('id')->all())->toContain($pemaSecond->id);
    app(CorrectClassPrice::class)->handle($pemaSecond, 'Was in VII');
    expect(FeeCharge::query()->where('enrolment_id', $pema->id)->where('source', 'ad_hoc')->orderBy('id')->get()->map(fn (FeeCharge $c): string => $c->amount->format())->all())->toBe(['Nu. 8,000.00', 'Nu. 8,000.00']);

    // Karma back in V: priced for her class again, but Nu. 8,000 was posted for VI: listed, and correcting takes it off
    // (from the half-year itself, for November to February: what the months not yet past are charged is V's again).
    app(ChangeClass::class)->handle(Enrolment::query()->findOrFail($karma->id), $sections['V']);
    expect(Worklist::classCorrections()->pluck('id')->all())->toContain($karmaSecond->id);
    app(CorrectClassPrice::class)->handle($karmaSecond, 'Back in V');
    $karmaDifference = FeeCharge::query()->where('enrolment_id', $karma->id)->where('source', 'ad_hoc')->sole();
    expect([Outstanding::ofCharge($karmaSecond)->format(), Outstanding::ofCharge($karmaDifference)->format()])->toBe(['Nu. 76,000.00', 'Nu. 8,000.00'])
        ->and(Worklist::classCorrections()->pluck('id')->all())->not->toContain($karmaSecond->id);
});

it('refuses a correction of a charge whose plan changed since with its own message (re-review N7)', function (): void {
    ['enrolments' => ['Pema' => $pema]] = naClassMoved(['Pema' => 'V']);
    $second = naTuition($pema, '2026-09-01');
    // Monthly from September as stored (as if before the charge): generation would no longer charge that half-year.
    FeeEnrolmentPlan::factory()->create(['fee_enrolment_id' => FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole()->id, 'plan' => FeePlan::Monthly, 'effective_from' => '2026-09-01']);

    expect(refusedWith(fn () => app(CorrectClassPrice::class)->handle($second, 'Was in VI')))->toBe('charge|fees.class_price.plan_changed');
});

it('settles a student who left, came back and left again inside one half-year (re-review N5)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    Carbon::setTestNow('2026-10-20 10:00:00');
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    Carbon::setTestNow('2026-11-15 10:00:00');
    $fe = naLeaveAndReturn($pema, '2026-04-10', '2026-07-06', $school, $principal, $accountant);
    app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-07-01'), 'Back from 6 July');

    // Left again on 20 July: August goes; May and June stay cancelled; March, April and July are owed.
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-07-20'], Student::query()->findOrFail($pema->student_id));
    expect(Worklist::leavers())->toBe([$fe->id]);
    app(SettleLeaver::class)->handle($fe, 'Left again');
    foreach (FeeAdjustmentRequest::query()->where('status', 'submitted')->get() as $request) {
        FeeCancellations::approve($school, $request, $principal, $accountant);
    }
    expect(Outstanding::ofCharge(naTuition($pema, '2026-03-01'))->format())->toBe('Nu. 42,000.00');
});

it('re-issues only from the month the student came back, worked out under the locks (re-review N6)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-11-01');
    $fe = naLeaveAndReturn($pema, '2026-04-30', '2026-08-03', $school, $principal, $accountant);

    expect(refusedWith(fn () => app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-06-01'), 'Back from June')))->toBe('from_month|fees.reissue.not_the_return');
});

it('keeps the months from a return the day after leaving when the section changes after it (re-review N10)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-11-01');
    $fe = naLeaveAndReturn($pema, '2026-04-30', '2026-05-01', $school, $principal, $accountant);
    $b = sectionIn(AcademicYear::query()->sole(), SchoolClass::query()->where('name', 'V')->sole(), 'B');
    app(ChangeSection::class)->handle(Enrolment::query()->findOrFail($pema->id), $b, CarbonImmutable::parse('2026-10-15'));

    expect(naReadmitted())->toBe([$fe->id => ['2026-05-01', null]]);
});

it('checks its own permission when it settles a charge (re-review N9)', function (): void {
    ['school' => $school, 'pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-11-01');
    $november = naTuition($pema, '2026-11-01');
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Facilitator));

    expect(fn () => Transactions::run(fn () => app(CancelCharge::class)->settleLocked($november, fn () => new LeaverCancellation($november->id, Money::ngultrum(1_000), null, CarbonImmutable::parse('2026-10-01')), 'Left', 'someone')))
        ->toThrow(AuthorizationException::class);
});

it('never cancels more months away than the re-issue reversed (re-review concern b)', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-11-01');
    $november = FeeCancellations::chargeFor($pema, '2026-11-01');

    expect(fn () => Transactions::run(fn () => app(CancelCharge::class)->rework($november,
        [new CancellationStep(CancellationStepKind::Cancel, null, Money::ngultrum(1_000))], 'Back', 'someone', null, Money::ngultrum(999))))
        ->toThrow(LogicException::class, 'A re-issue cancels no more than it reversed.');
});

/**
 * Pema's half-year from September corrected to VI on 15 November (Nu. 8,000 more for November to February).
 *
 * @return array{school: School, accountant: User, enrolments: array<string, Enrolment>, sections: array{V: Section, VI: Section, VII: Section}, second: FeeCharge}
 */
function naCorrectedToSix(): array
{
    $setup = naClassMoved(['Pema' => 'V']);
    $second = naTuition($setup['enrolments']['Pema'], '2026-09-01');
    app(CorrectClassPrice::class)->handle($second, 'Was in VI');

    return [...$setup, 'second' => $second];
}

it('nets a later correction against what is charged for the months not yet past then: on to VII in January (re-review P1)', function (): void {
    ['enrolments' => ['Pema' => $pema], 'sections' => $sections, 'second' => $second] = naCorrectedToSix();
    Carbon::setTestNow('2027-01-10 10:00:00');
    app(ChangeClass::class)->handle(Enrolment::query()->findOrFail($pema->id), $sections['VII']);

    // January and February: VII's Nu. 36,000, charged V's Nu. 28,000 and VI's Nu. 4,000 of the difference: Nu. 4,000 more.
    app(CorrectClassPrice::class)->handle($second, 'Was in VII');
    $differences = FeeCharge::query()->where('enrolment_id', $pema->id)->where('source', 'ad_hoc')->orderBy('id')->get();
    expect($differences->map(fn (FeeCharge $c): array => [$c->amount->format(), $c->covers_from?->toDateString()])->all())->toBe([['Nu. 8,000.00', '2026-11-01'], ['Nu. 4,000.00', '2027-01-01']]);
});

it('nets a later correction against what is charged for the months not yet past then: back to V in January (re-review P1)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'enrolments' => ['Pema' => $pema], 'sections' => $sections, 'second' => $second] = naCorrectedToSix();
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    Carbon::setTestNow('2027-01-10 10:00:00');
    app(ChangeClass::class)->handle(Enrolment::query()->findOrFail($pema->id), $sections['V']);

    // January and February are V's again: VI's Nu. 4,000 for them goes; November and December keep VI's price. Past
    // its issue month, the principal approves the cancellation.
    $correction = app(CorrectClassPrice::class)->handle($second, 'Back in V');
    expect($correction->months_from?->toDateString())->toBe('2027-01-01');
    FeeCancellations::approve($school, FeeAdjustmentRequest::query()->findOrFail($correction->fee_adjustment_request_id), $principal, $accountant);
    $difference = FeeCharge::query()->where('enrolment_id', $pema->id)->where('source', 'ad_hoc')->sole();
    expect([Outstanding::ofCharge($second)->format(), Outstanding::ofCharge($difference)->format()])->toBe(['Nu. 80,000.00', 'Nu. 8,000.00']);
});

it('nets against what a difference charge still charges, after it was cancelled by hand (re-review P4)', function (): void {
    ['enrolments' => ['Pema' => $pema], 'sections' => $sections, 'second' => $second] = naCorrectedToSix();
    $difference = FeeCharge::query()->where('enrolment_id', $pema->id)->where('source', 'ad_hoc')->sole();
    app(CancelCharge::class)->handle($difference, null, null, 'Charged in error');
    app(ChangeClass::class)->handle(Enrolment::query()->findOrFail($pema->id), $sections['VII']);

    // November to February at VII: Nu. 72,000, charged Nu. 56,000 (the difference is cancelled): Nu. 16,000 more.
    app(CorrectClassPrice::class)->handle($second, 'Was in VII');
    expect(FeeCharge::query()->where('enrolment_id', $pema->id)->where('source', 'ad_hoc')->orderByDesc('id')->first()?->amount->format())->toBe('Nu. 16,000.00');
});

it('lists a charge back in a class it was dealt with for once another class was dealt with since (re-review P2)', function (): void {
    ['enrolments' => ['Pema' => $pema], 'sections' => $sections, 'second' => $second] = naCorrectedToSix();
    app(ChangeClass::class)->handle(Enrolment::query()->findOrFail($pema->id), $sections['V']);
    app(CorrectClassPrice::class)->handle($second, 'Back in V');
    app(ChangeClass::class)->handle(Enrolment::query()->findOrFail($pema->id), $sections['VI']);

    // In VI again, at V's price: listed, and correcting charges VI's Nu. 8,000 again.
    expect(Worklist::classCorrections()->pluck('id')->all())->toContain($second->id);
    app(CorrectClassPrice::class)->handle($second, 'In VI after all');
    expect(FeeCharge::query()->where('enrolment_id', $pema->id)->where('source', 'ad_hoc')->orderBy('id')->get()->map(fn (FeeCharge $c): string => $c->amount->format())->all())->toBe(['Nu. 8,000.00', 'Nu. 8,000.00']);
});

it('carries a percentage concession onto a dearer difference, never a fixed one (re-review P3)', function (): void {
    ['enrolments' => ['Pema' => $pema]] = naClassMoved(['Pema' => 'V'], function (Enrolment $enrolment, School $school, User $accountant): void {
        $principal = FeeConcessions::userWith($school, Role::Principal);
        ActsInSchool::signedIn($school, $accountant);
        FeeConcessions::approve($school, FeeConcessions::propose($enrolment, null, 1_000), $principal, $accountant);
    });
    $second = naTuition($pema, '2026-09-01');

    app(CorrectClassPrice::class)->handle($second, 'Was in VI');
    // Nu. 1,000 a month off at V's price is Nu. 1,000 off at VI's too: the difference carries none.
    $difference = FeeCharge::query()->where('source', 'ad_hoc')->sole();
    expect(Outstanding::ofCharge($difference)->format())->toBe('Nu. 8,000.00');
});

it('lists advance freed by a refund voided or an allocation released, and the student page offers to apply it (carry 3)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-03-01');
    // Nu. 28,000 on 12 March: March, and Nu. 14,000 held, all of it asked back; April is charged and gets none of it.
    $payment = FeePayments::record([[$pema->student_id, 28_000]]);
    $refund = FeeRefunds::approve($school, FeeRefunds::request($payment->lines()->sole(), 14_000), $principal, $accountant);
    FeeDues::generate($pema, '2026-04-01');
    $student = Student::query()->findOrFail($pema->student_id);
    expect(Worklist::advance())->toBe([]);
    Livewire::test(StudentFees::class, ['student' => $student])->assertDontSee(__('fees.attention.apply'));

    // The approved refund is voided before it is paid: the advance is free again, and nothing applies it by itself.
    app(VoidRefund::class)->handle($refund, 'The family will keep it for April');
    expect(array_map(fn (Money $held): string => $held->format(), Worklist::advance()))->toBe([$pema->student_id => 'Nu. 14,000.00']);

    // The page says so and applies it, as Needs attention would.
    $page = Livewire::test(StudentFees::class, ['student' => $student])
        ->assertSee(__('fees.student.advance_could_apply', ['amount' => 'Nu. 14,000.00']));
    $page->call('applyAdvance');
    $page->assertHasNoErrors();
    $page->assertSee(trans_choice('fees.attention.advance_applied', 1, ['count' => 1]))
        ->assertDontSee(__('fees.student.advance_could_apply', ['amount' => 'Nu. 14,000.00']));
    expect(Worklist::advance())->toBe([]);

    // April's allocation released: the money is advance again, April owed again, and both say so.
    $april = FeeAllocation::query()->where('at_receipt', false)->sole();
    app(ReleaseAllocation::class)->handle($april, 'Applied to the wrong month');
    expect(array_keys(Worklist::advance()))->toBe([$pema->student_id]);
    Livewire::test(StudentFees::class, ['student' => $student])->assertSee(__('fees.attention.apply'));

    // Without fees.charge.adjust the page shows the advance but offers no Apply, and refuses it.
    ActsInSchool::signedIn($school, $principal);
    Livewire::test(StudentFees::class, ['student' => $student])->assertDontSee(__('fees.attention.apply'))->call('applyAdvance')->assertForbidden();
});

it('the accountant\'s home shows how many rows each Needs attention tab lists (C11 carry)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-03-01');
    FeePayments::record([[$pema->student_id, 28_000]]);
    // Pema is still on the default plan; nothing else is listed.
    expect(Worklist::counts())->toBe(['leavers' => 0, 'away' => 0, 'readmitted' => 0, 'class' => 0, 'plan' => 1, 'advance' => 0, 'cap' => 0]);
    ActsInSchool::none();

    http()->actingAs($accountant, 'web')->get("/s/{$school->slug}")->assertOk()
        ->assertSee(__('fees.attention.home.title'))
        ->assertSeeInOrder([__('fees.attention.home.leavers'), '0', __('fees.attention.home.plan'), '1'])
        ->assertSee(route('fees.attention.plan', ['school' => $school]), false);

    // The principal does not work the list: no card.
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    ActsInSchool::none();
    http()->actingAs($principal, 'web')->get("/s/{$school->slug}")->assertOk()->assertDontSee(__('fees.attention.home.title'));
});

it('says in the confirm dialog that undoing a dearer correction cancels on the charge itself and may need the principal (C11 re-review Q3)', function (): void {
    ['enrolments' => ['Pema' => $pema], 'sections' => $sections, 'second' => $second] = naCorrectedToSix();
    $line = __('fees.attention.correct_undo_warning');

    // A charge with no dearer correction standing: the dialog says nothing of it.
    $first = naTuition($pema, '2026-03-01');
    naPage('class')->call('askRowAction', 'correct', $first->id)->assertDontSee($line);

    // Back in V after a dearer correction: correcting again cancels on the half-year itself.
    app(ChangeClass::class)->handle(Enrolment::query()->findOrFail($pema->id), $sections['V']);
    naPage('class')->call('askRowAction', 'correct', $second->id)->assertSee($line);
});

it('settles a leaver after a cheaper correction counting its cancellation only against the months it took (C11 re-review Q2)', function (): void {
    // Pema, enrolled in VI and moved to V: her half-year from September is Nu. 96,000 at VI's price; corrected on 15
    // November, Nu. 8,000 comes off November to February (Nu. 2,000 a month), at once (issued today, unpaid).
    ['enrolments' => ['Pema' => $pema]] = naClassMoved(['Pema' => 'VI']);
    $second = naTuition($pema, '2026-09-01');
    $correction = app(CorrectClassPrice::class)->handle($second, 'In V since the start');
    expect([$correction->fee_charge_adjustment_id !== null, $correction->months_from?->toDateString(), Outstanding::ofCharge($second)->format()])->toBe([true, '2026-11-01', 'Nu. 88,000.00']);

    // She leaves in January: February goes at its price now, Nu. 14,000 (not Nu. 8,000, as if the correction's
    // Nu. 8,000 had all come off February).
    Carbon::setTestNow('2027-01-20 10:00:00');
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2027-01-20'], Student::query()->findOrFail($pema->student_id));
    app(SettleLeaver::class)->handle(FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole(), 'Left in January');
    $request = FeeAdjustmentRequest::query()->where('status', 'submitted')->sole();
    expect([$request->fee_charge_id, $request->amount->format(), $request->leaving_from?->toDateString()])->toBe([$second->id, 'Nu. 14,000.00', '2027-02-01']);
});

it('corrects the price only for the months not cancelled: a half-year with January and February cancelled by hand (C11 re-review Q1)', function (): void {
    // Pema, enrolled in V and moved to VI: her half-year from September is Nu. 84,000 at V's price. January and
    // February are cancelled by hand (Nu. 28,000). Corrected on 15 November: only November and December are still
    // charged, so VI's Nu. 2,000 a month more for them, Nu. 4,000 (not Nu. 8,000 for November to February).
    ['enrolments' => ['Pema' => $pema]] = naClassMoved(['Pema' => 'V']);
    $second = naTuition($pema, '2026-09-01');
    app(CancelCharge::class)->handle($second, null, CarbonImmutable::parse('2027-01-01'), 'Away in January and February');
    expect(Outstanding::ofCharge($second)->format())->toBe('Nu. 56,000.00');

    app(CorrectClassPrice::class)->handle($second, 'Was in VI');
    $difference = FeeCharge::query()->where('enrolment_id', $pema->id)->where('source', 'ad_hoc')->sole();
    expect([$difference->amount->format(), $difference->covers_from?->toDateString()])->toBe(['Nu. 4,000.00', '2026-11-01']);
});

it('corrects the price for what a cancellation by amount leaves of each month, and for months all cancelled not at all (C11 re-review Q1)', function (): void {
    // Nu. 21,000 off the half-year by hand, months unknown: spread over its six months (Nu. 3,500 each), so each of
    // November to February is charged Nu. 10,500 of V's 14,000: VI's price on what is left, Nu. 1,500 more each.
    ['enrolments' => ['Pema' => $pema, 'Karma' => $karma]] = naClassMoved(['Pema' => 'V', 'Karma' => 'V']);
    $second = naTuition($pema, '2026-09-01');
    app(CancelCharge::class)->handle($second, Money::ngultrum(21_000), null, 'Agreed with the family');
    app(CorrectClassPrice::class)->handle($second, 'Was in VI');
    expect(FeeCharge::query()->where('enrolment_id', $pema->id)->where('source', 'ad_hoc')->sole()->amount->format())->toBe('Nu. 6,000.00');

    // Karma's half-year, all of it cancelled by hand from November: nothing is left to correct.
    $karmas = naTuition($karma, '2026-09-01');
    app(CancelCharge::class)->handle($karmas, null, CarbonImmutable::parse('2026-11-01'), 'Away from November');
    expect(refusedWith(fn () => app(CorrectClassPrice::class)->handle($karmas, 'Was in VI')))->toBe('charge|fees.class_price.no_difference');
});

/**
 * The worklist's months away as [left, from, back] for each gap, by fee enrolment.
 *
 * @return array<string, list<array{string, string, string}>>
 */
function naAway(): array
{
    return array_map(fn (array $gaps): array => array_map(fn (array $m): array => [$m['left']->toDateString(), $m['from']->toDateString(), $m['back']->toDateString()], $gaps), Worklist::away());
}

/** $pema leaves on $leftOn and comes back on $back into her first section, never settled (C11 M6). */
function naBackUnsettled(Enrolment $pema, string $leftOn, string $back): FeeEnrolment
{
    $student = Student::query()->findOrFail($pema->student_id);
    $section = naSection($pema);
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => $leftOn], $student);
    app(ReadmitStudent::class)->handle($student->refresh(), $section, CarbonImmutable::parse($back));

    return FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole();
}

it('lists a student re-admitted before being settled and settles the months away (C11 M6)', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-11-01');
    // Left on 30 April, back on 3 August, never settled: May, June and July are still charged.
    $fe = naBackUnsettled($pema, '2026-04-30', '2026-08-03');
    expect(naAway())->toBe([$fe->id => [['2026-04-30', '2026-05-01', '2026-08-01']]])
        ->and(Worklist::readmitted())->toBe([])
        ->and(Worklist::counts()['away'])->toBe(1);
    // The close of April (she left on its last day) is held, and says why; March's is not.
    $away = fn (string $month): array => array_values(array_map(fn (CloseCheckResult $r): array => [$r->passed, $r->message], array_filter(app(FeesCloseChecks::class)->forMonth(CarbonImmutable::parse($month)), fn (CloseCheckResult $r): bool => $r->name === FeesCloseChecks::AWAY_WAITING)));
    expect($away('2026-04-01'))->toBe([[false, trans_choice('fees.close.away_waiting', 1)]])
        ->and($away('2026-03-01'))->toBe([[true, null]]);

    $page = naPage('away')->assertSee('Pema Dorji')->assertSee('May 2026');
    $page->call('runRowAction', 'settle_away', $fe->id, 'Away from May to July');
    $page->assertHasNoErrors();
    $page->assertSee(trans_choice('fees.attention.away_settled', 3, ['count' => 3]));

    // May, June and July cancelled at once (unpaid, in their issue month), each marked as months away.
    foreach (['2026-05-01', '2026-06-01', '2026-07-01'] as $month) {
        $charge = naTuition($pema, $month);
        $mark = FeeChargeAdjustment::query()->where('fee_charge_id', $charge->id)->sole();
        expect([Outstanding::ofCharge($charge)->format(), $mark->leaving_from?->toDateString(), $mark->leaving_to?->toDateString(), $mark->left_on?->toDateString()])
            ->toBe(['Nu. 0.00', $month, $month, '2026-04-30']);
    }
    expect(Outstanding::ofCharge(naTuition($pema, '2026-08-01'))->format())->toBe('Nu. 14,000.00')
        ->and(Worklist::away())->toBe([])
        ->and(Worklist::readmitted())->toBe([])
        ->and(AuditEvent::query()->where('action', SettleAwayMonths::AUDIT)->sole()->after)->toMatchArray(['away' => [['left_on' => '2026-04-30', 'from' => '2026-05-01', 'back' => '2026-08-01']], 'cancelled' => 3, 'requested' => 0]);

    // A second click finds nothing more to settle.
    expect(app(SettleAwayMonths::class)->handle($fe, 'Again'))->toBe(0);
});

it('settles the months away through the principal where needed, and the approved mark is never offered for re-issue (C11 M6)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    FeeDues::generate($pema, '2026-11-01');
    // March's Nu. 14,000 paid on the first half-year: part paid, so its cancellation waits for the principal; the
    // second half-year, unpaid and issued this month, is cancelled at once.
    FeePayments::record([[$pema->student_id, 14_000]]);
    $fe = naBackUnsettled($pema, '2026-04-30', '2026-10-05');
    expect(array_keys(Worklist::away()))->toBe([$fe->id]);

    expect(app(SettleAwayMonths::class)->handle($fe, 'Away from May to September'))->toBe(2);
    $request = FeeAdjustmentRequest::query()->where('status', 'submitted')->sole();
    // March to August: May to August, Nu. 56,000 (waiting); September to February: September, Nu. 14,000 (at once).
    expect([$request->amount->format(), $request->leaving_from?->toDateString(), $request->leaving_to?->toDateString(), $request->left_on?->toDateString()])->toBe(['Nu. 56,000.00', '2026-05-01', '2026-08-01', '2026-04-30'])
        // A request waiting: not listed again meanwhile, and a second click asks nothing more.
        ->and(Worklist::away())->toBe([])
        ->and(app(SettleAwayMonths::class)->handle($fe, 'Again'))->toBe(0);

    FeeCancellations::approve($school, $request, $principal, $accountant);
    $marks = FeeChargeAdjustment::query()->whereNotNull('leaving_from')->orderBy('amount')->get();
    expect($marks->map(fn (FeeChargeAdjustment $m): array => [$m->amount->format(), $m->leaving_from?->toDateString(), $m->leaving_to?->toDateString()])->all())
        ->toBe([['Nu. 14,000.00', '2026-09-01', '2026-09-01'], ['Nu. 56,000.00', '2026-05-01', '2026-08-01']])
        ->and(Outstanding::ofCharge(naTuition($pema, '2026-03-01'))->format())->toBe('Nu. 14,000.00')
        ->and(Worklist::away())->toBe([])
        ->and(Worklist::readmitted())->toBe([]);
});

it('refuses to settle months away for a student never away (C11 M6)', function (): void {
    ['school' => $school, 'pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-11-01');
    $fe = FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole();

    expect(refusedWith(fn () => app(SettleAwayMonths::class)->handle($fe, 'Never away')))->toBe('enrolment|fees.away.none')
        ->and(refusedWith(fn () => app(SettleAwayMonths::class)->handle($fe, ' ')))->toBe('reason|fees.away.reason_required');

    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Facilitator));
    expect(fn () => app(SettleAwayMonths::class)->handle($fe, 'No'))->toThrow(AuthorizationException::class);
});

it('settles the months away in the settlement\'s lock order (C11 M6, plan Global Constraints)', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-11-01');
    $fe = naBackUnsettled($pema, '2026-04-30', '2026-08-03');

    $locks = LockOrder::record(fn () => app(SettleAwayMonths::class)->handle($fe, 'Away from May to July'));

    // As SettleLeaver: the student, the People enrolment, every fee enrolment, then the month; nothing paid moves.
    expect(array_slice($locks, 0, 4))->toBe(['students key share', 'enrolments share', 'fee_enrolments update', 'fiscal_periods share']);
});

it('lists and settles the months away of a student who came back and left again before being settled (C12 review M4)', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-11-01');
    // Away May to July, back in August, then left again at the end of September: the earlier gap is still charged.
    $fe = naBackUnsettled($pema, '2026-04-30', '2026-08-03');
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-09-30'], Student::query()->findOrFail($pema->student_id));
    expect(naAway())->toBe([$fe->id => [['2026-04-30', '2026-05-01', '2026-08-01']]]);

    // Settling the leaving takes October on; settling the months away takes May to July.
    app(SettleLeaver::class)->handle($fe, 'Left again');
    expect(app(SettleAwayMonths::class)->handle($fe, 'Away from May to July'))->toBe(3)
        ->and(naAway())->toBe([])
        ->and(array_map(fn (string $month): string => Outstanding::ofCharge(naTuition($pema, $month))->format(), ['2026-05-01', '2026-08-01', '2026-09-01', '2026-10-01']))
        ->toBe(['Nu. 0.00', 'Nu. 14,000.00', 'Nu. 14,000.00', 'Nu. 0.00']);
});

it('reads every gap: two times away, each settled (C12 review M4)', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-11-01');
    $fe = naBackUnsettled($pema, '2026-03-31', '2026-05-04');
    naBackUnsettled($pema, '2026-06-30', '2026-09-01');
    expect(naAway())->toBe([$fe->id => [['2026-03-31', '2026-04-01', '2026-05-01'], ['2026-06-30', '2026-07-01', '2026-09-01']]]);

    expect(app(SettleAwayMonths::class)->handle($fe, 'Away twice'))->toBe(3)
        ->and(naAway())->toBe([]);
});

it('settles the months away of a half-year with a concession and money paid, and it drops off the list (C12 review I1)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    FeeConcessions::approve($school, FeeConcessions::propose($pema, '0.50'), $principal, $accountant);
    // Setting the plan charges both half-years at once (SetFeePlan's own run), the concession with them.
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    $first = naTuition($pema, '2026-03-01');
    // March to August, Nu. 84,000 less half: Nu. 42,000 owed, Nu. 35,000 of it paid (Nu. 7,000 owed). Away May and
    // June: only the gross whose net is the Nu. 7,000 owed may go (Nu. 14,000); more would release money paid.
    FeePayments::record([[$pema->student_id, 35_000]]);
    $fe = naBackUnsettled($pema, '2026-04-30', '2026-07-01');
    expect(array_keys(Worklist::away()))->toBe([$fe->id]);

    app(SettleAwayMonths::class)->handle($fe, 'Away May and June');
    $request = FeeAdjustmentRequest::query()->where('fee_charge_id', $first->id)->where('status', 'submitted')->sole();
    expect($request->amount->format())->toBe('Nu. 14,000.00');
    // The principal can approve it (it releases nothing paid), and the student is no longer listed.
    FeeCancellations::approve($school, $request, $principal, $accountant);
    expect($request->refresh()->status->value)->toBe('approved')
        ->and(Outstanding::ofCharge($first)->format())->toBe('Nu. 0.00')
        ->and(Worklist::away())->toBe([]);
});

it('corrects a charge whose instalment the two classes split in different months, both ways round (re-review R1)', function (): void {
    // VI's tuition is Nu. 17,000 from December; V's stays Nu. 14,000. Published before the plans are set, so each
    // half-year in VI is split at December (ruling I2) and each in V is one charge.
    $dearerSix = function (): void {
        if (FeeScheduleVersion::query()->count() > 1) {
            return;
        }
        FeeDues::republish(AcademicYear::query()->sole(), '2026-12-01', 'TUI', Money::ngultrum(17_000), SchoolClass::query()->where('name', 'VI')->sole()->id);
    };
    ['enrolments' => ['Pema' => $pema, 'Karma' => $karma, 'Dawa' => $dawa]] = naClassMoved(['Pema' => 'V', 'Karma' => 'VI', 'Dawa' => 'V'], $dearerSix);

    // Pema was charged in V as one charge (Nu. 84,000), and is in VI now, priced in two parts: September to November
    // Nu. 48,000 and December to February Nu. 51,000. November to February are not yet past, each at its own part's
    // price: November Nu. 16,000 and December to February Nu. 51,000, less 4 x 14,000 charged.
    $pemaSecond = naTuition($pema, '2026-09-01');
    expect($pemaSecond->amount->format())->toBe('Nu. 84,000.00');
    app(CorrectClassPrice::class)->handle($pemaSecond, 'Was in VI all along');
    expect(FeeCharge::query()->where('enrolment_id', $pema->id)->where('source', 'ad_hoc')->sole()->amount->format())->toBe('Nu. 11,000.00')
        ->and(AuditEvent::query()->where('action', CorrectClassPrice::AUDIT)->sole()->after)->toMatchArray(['priced_now' => 9_900_000, 'difference' => 1_100_000]);

    // Karma was charged in VI in two parts (Nu. 48,000 and Nu. 51,000), and is in V now: each part priced for its
    // own months at V's price. November of the first: 14,000 less 16,000; December to February: 42,000 less 51,000.
    $karmaFirst = naTuition($karma, '2026-09-01');
    $karmaLater = naTuition($karma, '2026-12-01');
    expect([$karmaFirst->amount->format(), $karmaLater->amount->format()])->toBe(['Nu. 48,000.00', 'Nu. 51,000.00']);
    app(CorrectClassPrice::class)->handle($karmaFirst, 'Was in V all along');
    app(CorrectClassPrice::class)->handle($karmaLater, 'Was in V all along');
    expect([Outstanding::ofCharge($karmaFirst)->format(), Outstanding::ofCharge($karmaLater)->format()])->toBe(['Nu. 46,000.00', 'Nu. 42,000.00']);

    // Dawa, as Pema, with February cancelled by hand first: November Nu. 16,000, December and January Nu. 17,000 each,
    // less the Nu. 42,000 still charged for those three months.
    $dawaSecond = naTuition($dawa, '2026-09-01');
    app(CancelCharge::class)->handle($dawaSecond, null, CarbonImmutable::parse('2027-02-01'), 'Leaves before February');
    app(CorrectClassPrice::class)->handle($dawaSecond, 'Was in VI all along');
    expect(FeeCharge::query()->where('enrolment_id', $dawa->id)->where('source', 'ad_hoc')->sole()->amount->format())->toBe('Nu. 8,000.00');
});

it('heads the months away "Months away" on the Re-admitted tab as on the Months away to settle tab, with the same months (final review C, m54)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    Carbon::setTestNow('2026-10-20 10:00:00');
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    Carbon::setTestNow('2026-11-15 10:00:00');
    naLeaveAndReturn($pema, '2026-04-10', '2026-07-06', $school, $principal, $accountant);

    Livewire::test(NeedsAttention\Readmitted::class)->assertOk()->assertSee(__('fees.attention.away_months'))->assertDontSee('stay cancelled')->assertSee(MonthLabels::range(CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-06-01')));
});
