<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\AddAdHocCharge;
use App\Modules\Fees\Actions\ApplyAdvance;
use App\Modules\Fees\Actions\ApproveAdjustmentRequest;
use App\Modules\Fees\Actions\ApproveDepositRelease;
use App\Modules\Fees\Actions\CancelCharge;
use App\Modules\Fees\Actions\CorrectClassPrice;
use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\Input\RecordDepositInput;
use App\Modules\Fees\Actions\Input\RecordPaymentInput;
use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\RecordDeposit;
use App\Modules\Fees\Actions\RecordOpeningCredit;
use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\Actions\ReissueCancelledMonths;
use App\Modules\Fees\Actions\ReleaseAllocation;
use App\Modules\Fees\Actions\RequestDepositRelease;
use App\Modules\Fees\Actions\RequestWriteOff;
use App\Modules\Fees\Actions\Reversal;
use App\Modules\Fees\Actions\SettleAwayMonths;
use App\Modules\Fees\Actions\SettleLeaver;
use App\Modules\Fees\Actions\SettlePlanDiscount;
use App\Modules\Fees\Actions\VoidDepositRelease;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Ledger\FeesCloseChecks;
use App\Modules\Fees\Livewire\Approvals\DepositReleases as DepositReleaseApprovals;
use App\Modules\Fees\Livewire\StudentFees;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeeScheduleLine;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\AdjustmentJournal;
use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Queries\DepositsHeld;
use App\Modules\Fees\Queries\NeedsAttention;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\Queries\PlanDiscountOffers;
use App\Modules\Fees\Reports\FeeReports;
use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\People\Actions\ChangeClass;
use App\Modules\People\Actions\ReadmitStudent;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\DepositReleases;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\FeeRace;
use Tests\Support\LedgerChart;
use Tests\Support\LockOrder;
use Tests\Support\Periods;
use Tests\Support\RaceHolder;

/*
 * A plan discount taken back when what earned it goes (pilot plan F2.3; spec 6.1; R31, R32; Review Focus 4): a void
 * or a release of the money that earned it, a cancellation or a write-off of the charge; and given when such a change
 * brings a charge within the rule. The pilot's prices: tuition Nu. 12,500 a month, annual 5% off if paid within 30
 * days, so the year's charge issued on 1 March is Nu. 1,50,000 with Nu. 7,500 to earn by 31 March (net Nu. 1,42,500).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    app()->forgetInstance(AccessContext::class);
    ActsInSchool::none();
});

/**
 * FeeDues' school with the pilot's schedule from March 2026 (V at $five a month, and VI at $six when given), annual
 * the default plan at 5% within 30 days; Pema enrolled in V from March, her charge made on 1 March; a principal.
 *
 * @return array{school: School, accountant: User, principal: User, year: AcademicYear, section: Section, pema: Enrolment, charge: FeeCharge}
 */
function pdlSchool(?int $six = null): array
{
    $fixture = FeeDues::school(publish: false);
    $draft = FeeScheduleVersion::query()->where('academic_year_id', $fixture['year']->id)->with('terms')->sole();
    $tui = FeeDues::head('TUI');
    $lines = [['head_id' => $tui->id, 'class_id' => null, 'amount' => Money::ngultrum(12_500)]];
    if ($six !== null) {
        $sixClass = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
        $lines[] = ['head_id' => $tui->id, 'class_id' => $sixClass->id, 'amount' => Money::ngultrum($six)];
    }
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'), $lines, [...$draft->rates(), 'annual' => '0.05'], ['annual' => 30]);
    app(SaveSetting::class)->handle('fees.default_plan', 'annual');
    $principal = FeeConcessions::userWith($fixture['school'], Role::Principal);
    ActsInSchool::signedIn($fixture['school'], $fixture['accountant']);
    $pema = FeeEnrolments::enrol($fixture['section']);
    FeeDues::generate($pema, '2026-03-01');

    return [...$fixture, 'principal' => $principal, 'pema' => $pema, 'charge' => pdlCharge($pema)];
}

function pdlCharge(Enrolment $enrolment): FeeCharge
{
    return FeeCharge::query()->where('enrolment_id', $enrolment->id)->where('fee_head_id', FeeDues::head('TUI')->id)->orderBy('id')->firstOrFail();
}

/**
 * $ngultrum for $enrolment's student received on $on, its own journal number; $split [] keeps it all in advance.
 *
 * @param  list<array{chargeId: string, amount: Money}>|null  $split
 */
function pdlPay(Enrolment $enrolment, int $ngultrum, string $on, ?array $split = null): FeePayment
{
    return FeePayments::record([new PaymentLineInput($enrolment->student_id, Money::ngultrum($ngultrum), $split)], on: $on,
        ref: 'MB-PDL-'.strtoupper(substr(str_replace('-', '', (string) Str::uuid7()), -12)));
}

/**
 * The plan discount rows of $charge, oldest first: [amount, effective on, `given` or `taken back`].
 *
 * @return list<array{string, string, string}>
 */
function pdlDiscounts(FeeCharge $charge): array
{
    return array_values(FeeChargeAdjustment::query()->where('fee_charge_id', $charge->id)->where('kind', AdjustmentKind::PlanDiscount)->orderBy('id')->get()
        ->map(fn (FeeChargeAdjustment $a): array => [$a->amount->format(), $a->effective_on->toDateString(), $a->reverses_adjustment_id === null ? 'given' : 'taken back'])->all());
}

/**
 * The allocations in force on $charge as [amount, allocated on].
 *
 * @return list<array{string, string}>
 */
function pdlPlacedOn(FeeCharge $charge): array
{
    return array_values(Outstanding::allocationsInForce()->where('fee_allocations.fee_charge_id', $charge->id)->orderBy('fee_allocations.id')->get()
        ->map(fn (FeeAllocation $a): array => [$a->amount->format(), $a->allocated_on->toDateString()])->all());
}

function pdlOwed(FeeCharge $charge): string
{
    return Outstanding::ofCharge($charge)->format();
}

function pdlAdvance(Enrolment $enrolment): string
{
    return (Outstanding::advancePerStudent()[$enrolment->student_id] ?? Money::zero())->format();
}

/** The journal of a reversed plan discount: its date. */
function pdlReversedOn(FeeChargeAdjustment $discount): ?string
{
    return app(SourceJournals::class)->journal(AdjustmentJournal::SOURCE_TYPE, $discount->id, 'reversed')?->entryDate->toDateString();
}

function pdlDiscount(FeeCharge $charge): FeeChargeAdjustment
{
    return FeeChargeAdjustment::query()->where('fee_charge_id', $charge->id)->where('kind', AdjustmentKind::PlanDiscount)->whereNull('reverses_adjustment_id')->orderBy('id')->firstOrFail();
}

/**
 * $decide run as the principal, the accountant signed in again after.
 *
 * @param  array{school: School, principal: User, accountant: User}  $fixture
 */
function pdlAsPrincipal(array $fixture, Closure $decide): void
{
    FeeConcessions::decideAs($fixture['school'], $fixture['principal'], $fixture['accountant'], function () use ($decide): bool {
        $decide();

        return true;
    });
}

/**
 * The request waiting on $charge approved by the principal.
 *
 * @param  array{school: School, principal: User, accountant: User}  $fixture
 */
function pdlApprove(array $fixture, FeeCharge $charge): void
{
    $request = FeeAdjustmentRequest::query()->where('fee_charge_id', $charge->id)->latest('id')->firstOrFail();
    pdlAsPrincipal($fixture, fn () => app(ApproveAdjustmentRequest::class)->handle($request));
}

it('takes the discount back when the cheque that earned it is voided: P23 is reversed and the charge owes Nu. 1,50,000 again', function (): void {
    ['pema' => $pema, 'charge' => $charge] = pdlSchool();
    $cheque = pdlPay($pema, 142_500, '2026-03-20');
    expect(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-03-20', 'given']]);

    app(VoidPayment::class)->handle($cheque, 'Bounced');

    expect(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-03-20', 'given'], ['Nu. 7,500.00', '2026-03-20', 'taken back']])
        ->and(pdlReversedOn(pdlDiscount($charge)))->toBe('2026-03-20')
        ->and(pdlOwed($charge))->toBe('Nu. 150,000.00')
        ->and(AuditEvent::query()->where('action', SettlePlanDiscount::TAKEN_BACK)->count())->toBe(1);
    DepositReleases::assertTied($pema->student_id);
});

it('voids the first of two in-time payments, 5 March and 20 March: the taking back is dated 20 March, not 5 March, and is not refused', function (): void {
    ['pema' => $pema, 'charge' => $charge] = pdlSchool();
    $first = pdlPay($pema, 100_000, '2026-03-05');
    pdlPay($pema, 42_500, '2026-03-20');
    expect(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-03-20', 'given']]);

    // The 5 March cheque's money is released on 5 March; the discount was given on 20 March, so it is taken back then.
    app(VoidPayment::class)->handle($first, 'Bounced');

    expect(pdlDiscounts($charge)[1])->toBe(['Nu. 7,500.00', '2026-03-20', 'taken back'])
        ->and(pdlReversedOn(pdlDiscount($charge)))->toBe('2026-03-20')
        ->and(pdlOwed($charge))->toBe('Nu. 107,500.00');
    DepositReleases::assertTied($pema->student_id);
});

it('reverses the discount once, not twice, when a cancellation releases the allocation that earned it', function (): void {
    $fixture = pdlSchool();
    ['pema' => $pema, 'charge' => $charge] = $fixture;
    pdlPay($pema, 142_500, '2026-03-20');

    // Paid on: the principal decides (design 6.3). Released, the discount reversed in the plan, the whole cancelled.
    app(CancelCharge::class)->handle($charge, null, null, 'Charged in error');
    pdlApprove($fixture, $charge);

    expect(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-03-20', 'given'], ['Nu. 7,500.00', '2026-11-15', 'taken back']])
        ->and(FeeChargeAdjustment::query()->where('fee_charge_id', $charge->id)->where('kind', AdjustmentKind::Cancellation)->sole()->amount->format())->toBe('Nu. 150,000.00')
        ->and(pdlOwed($charge))->toBe('Nu. 0.00')
        ->and(pdlAdvance($pema))->toBe('Nu. 142,500.00')
        ->and(AuditEvent::query()->where('action', SettlePlanDiscount::TAKEN_BACK)->count())->toBe(1);
    DepositReleases::assertTied($pema->student_id);
});

it('takes the whole discount back when a class correction to a cheaper class cancels part of the charge', function (): void {
    $fixture = pdlSchool(six: 14_000);
    ['year' => $year, 'section' => $fiveA] = $fixture;
    // Karma in VI: Nu. 1,68,000 with Nu. 8,400 to earn; Nu. 1,59,600 on 20 March earns it.
    $sixA = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => SchoolClass::query()->where('name', 'VI')->sole()->id, 'name' => 'A']);
    $karma = FeeEnrolments::enrol($sixA, 'Karma');
    FeeDues::generate($karma, '2026-03-01');
    $charge = pdlCharge($karma);
    pdlPay($karma, 159_600, '2026-03-20');
    expect(pdlDiscounts($charge))->toBe([['Nu. 8,400.00', '2026-03-20', 'given']]);

    // Moved to V: November to February at V's full Nu. 50,000 against VI's Nu. 56,000, Nu. 6,000 cancelled; the
    // cancellation ends the offer, so the whole Nu. 8,400 is taken back (R31), and never written again.
    app(ChangeClass::class)->handle(Enrolment::query()->findOrFail($karma->id), $fiveA);
    app(CorrectClassPrice::class)->handle($charge, 'Was in V all along');
    pdlApprove($fixture, $charge);

    expect(pdlDiscounts($charge))->toBe([['Nu. 8,400.00', '2026-03-20', 'given'], ['Nu. 8,400.00', '2026-11-15', 'taken back']])
        ->and(FeeChargeAdjustment::query()->where('fee_charge_id', $charge->id)->where('kind', AdjustmentKind::Cancellation)->sole()->amount->format())->toBe('Nu. 6,000.00')
        ->and(pdlOwed($charge))->toBe('Nu. 2,400.00');
    DepositReleases::assertTied($karma->student_id);
});

it('gives it again when the voided payment is replaced by one received by 31 March, and not when the replacement is received on 1 April', function (): void {
    ['pema' => $pema, 'charge' => $charge, 'section' => $section] = pdlSchool();
    app(VoidPayment::class)->handle(pdlPay($pema, 142_500, '2026-03-20'), 'Bounced');
    pdlPay($pema, 142_500, '2026-03-31');
    expect(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-03-20', 'given'], ['Nu. 7,500.00', '2026-03-20', 'taken back'], ['Nu. 7,500.00', '2026-03-31', 'given']])
        ->and(pdlOwed($charge))->toBe('Nu. 0.00');

    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-03-01');
    $hers = pdlCharge($karma);
    app(VoidPayment::class)->handle(pdlPay($karma, 142_500, '2026-03-20'), 'Bounced');
    pdlPay($karma, 142_500, '2026-04-01');
    expect(pdlDiscounts($hers))->toBe([['Nu. 7,500.00', '2026-03-20', 'given'], ['Nu. 7,500.00', '2026-03-20', 'taken back']])
        ->and(pdlOwed($hers))->toBe('Nu. 7,500.00');
    DepositReleases::assertTied($karma->student_id);
});

it('takes it back when an allocation of in-time money is released to advance', function (): void {
    ['pema' => $pema, 'charge' => $charge] = pdlSchool();
    pdlPay($pema, 142_500, '2026-03-20');

    app(ReleaseAllocation::class)->handle(FeeAllocation::query()->where('fee_charge_id', $charge->id)->sole(), 'Put on the wrong child');

    expect(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-03-20', 'given'], ['Nu. 7,500.00', '2026-11-15', 'taken back']])
        ->and(pdlOwed($charge))->toBe('Nu. 150,000.00')
        ->and(pdlAdvance($pema))->toBe('Nu. 142,500.00');
    DepositReleases::assertTied($pema->student_id);
});

it('gives it when a late allocation is released and the in-time money already covers Nu. 1,42,500', function (): void {
    ['pema' => $pema, 'charge' => $charge] = pdlSchool();
    $late = pdlPay($pema, 5_000, '2026-04-05');
    pdlPay($pema, 142_500, '2026-03-25');
    expect(pdlOwed($charge))->toBe('Nu. 2,500.00');

    app(ReleaseAllocation::class)->handle(FeeAllocation::query()->whereIn('fee_payment_line_id', $late->lines()->select('id'))->sole(), 'Belongs to the bus fee');

    expect(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-11-15', 'given']])
        ->and(pdlOwed($charge))->toBe('Nu. 0.00')
        ->and(pdlAdvance($pema))->toBe('Nu. 5,000.00');
    DepositReleases::assertTied($pema->student_id);
});

it('gives it at the void when the late money voided leaves in-time money at the net price: nothing owed (F2.2 review I1)', function (): void {
    ['pema' => $pema, 'charge' => $charge] = pdlSchool();
    $late = pdlPay($pema, 5_000, '2026-04-05');
    pdlPay($pema, 142_500, '2026-03-25');

    app(VoidPayment::class)->handle($late, 'Bounced');

    // Given on the void's last day, the day the late money's journal is reversed (5 April, its month open).
    expect(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-04-05', 'given']])
        ->and(pdlOwed($charge))->toBe('Nu. 0.00')
        ->and(pdlAdvance($pema))->toBe('Nu. 0.00');
    DepositReleases::assertTied($pema->student_id);
});

it('gives it at the void of late money when in-time money is over the net price: the surplus goes back to advance (the mirror of F2.2 review I1)', function (): void {
    ['pema' => $pema, 'charge' => $charge] = pdlSchool();
    $late = pdlPay($pema, 5_000, '2026-04-05');
    // Nu. 1,50,000 back-dated in time: Nu. 1,45,000 placed (R172), Nu. 5,000 in advance.
    pdlPay($pema, 150_000, '2026-03-25');
    expect(pdlOwed($charge))->toBe('Nu. 0.00')->and(pdlAdvance($pema))->toBe('Nu. 5,000.00');

    app(VoidPayment::class)->handle($late, 'Bounced');

    // The Nu. 1,45,000 released whole and Nu. 1,42,500 of it put back, the discount given: Nu. 7,500 in advance.
    expect(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-04-05', 'given']])
        ->and(pdlOwed($charge))->toBe('Nu. 0.00')
        ->and(Outstanding::allocationsInForce()->where('fee_allocations.fee_charge_id', $charge->id)->sole()->amount->format())->toBe('Nu. 142,500.00')
        ->and(pdlAdvance($pema))->toBe('Nu. 7,500.00')
        // The move of other payments' money is audited (final review B, M5).
        ->and(AuditEvent::query()->where('action', SettlePlanDiscount::SURPLUS_MOVED)->sole()->after)
        ->toMatchArray(['released' => 14_500_000, 'put_back' => 14_250_000, 'effective_on' => '2026-04-05']);
    DepositReleases::assertTied($pema->student_id);
});

it('gives it at a release by hand of late money when in-time money is over the net price: the surplus goes back to advance, as at a void', function (): void {
    ['pema' => $pema, 'charge' => $charge] = pdlSchool();
    $late = pdlPay($pema, 5_000, '2026-04-05');
    // Nu. 1,50,000 back-dated in time: Nu. 1,45,000 placed (R172), Nu. 5,000 in advance.
    pdlPay($pema, 150_000, '2026-03-25');

    app(ReleaseAllocation::class)->handle(FeeAllocation::query()->whereIn('fee_payment_line_id', $late->lines()->select('id'))->sole(), 'Belongs to the bus fee');

    // The Nu. 1,45,000 released and Nu. 1,42,500 of it put back today, the discount given: the late Nu. 5,000, the
    // Nu. 5,000 never placed and the Nu. 2,500 the discount frees are in advance.
    expect(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-11-15', 'given']])
        ->and(pdlOwed($charge))->toBe('Nu. 0.00')
        ->and(Outstanding::allocationsInForce()->where('fee_allocations.fee_charge_id', $charge->id)->sole()->amount->format())->toBe('Nu. 142,500.00')
        ->and(pdlAdvance($pema))->toBe('Nu. 12,500.00');
    DepositReleases::assertTied($pema->student_id);
});

it('dates the surplus move and the discount at a void no earlier than the in-time money was booked: never in a month before it (F2.3 review I1)', function (): void {
    // The clock runs forward from the setup, so no journal is made after a close the books record as later.
    Carbon::setTestNow('2026-04-28 10:00:00');
    $fixture = pdlSchool();
    ['pema' => $pema, 'charge' => $charge] = $fixture;
    // Nu. 5,000 late, entered on 28 April with April open.
    $late = pdlPay($pema, 5_000, '2026-04-28');
    // On 3 May, March closed: Nu. 1,50,000 received on 25 March is booked on 3 May; Nu. 1,45,000 placed (R172).
    Carbon::setTestNow('2026-05-03 10:00:00');
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole());
    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(150_000))], on: '2026-03-25', ref: 'MB-PDL-I1-0503', postOnToday: true);
    expect(pdlPlacedOn($charge))->toBe([['Nu. 5,000.00', '2026-04-28'], ['Nu. 145,000.00', '2026-05-03']]);

    // The Nu. 5,000 bounces on 4 May: its release lands on 28 April, its own day; the 3 May money moves on 3 May.
    Carbon::setTestNow('2026-05-04 10:00:00');
    pdlAsPrincipal($fixture, fn () => app(VoidPayment::class)->handle($late, 'Bounced'));

    expect(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-05-03', 'given']])
        ->and(pdlPlacedOn($charge))->toBe([['Nu. 142,500.00', '2026-05-03']])
        // Every release of the charge's money: the late Nu. 5,000 on 28 April, the 3 May money on 3 May.
        ->and(FeeAllocation::query()->where('fee_charge_id', $charge->id)->whereNotNull('releases_allocation_id')->orderBy('allocated_on')->get()
            ->map(fn (FeeAllocation $a): array => [$a->amount->format(), $a->allocated_on->toDateString()])->all())->toBe([['Nu. 5,000.00', '2026-04-28'], ['Nu. 145,000.00', '2026-05-03']])
        ->and(pdlOwed($charge))->toBe('Nu. 0.00')
        ->and(pdlAdvance($pema))->toBe('Nu. 7,500.00');
    DepositReleases::assertTied($pema->student_id);
    // April's books hold none of May's money: the student's receivable at the end of April is the full charge.
    expect(app(PartyBalances::class)->balance(ChargeIssued::RECEIVABLE, PartyKind::Student, $pema->student_id, CarbonImmutable::parse('2026-04-30'))->format())->toBe('Nu. 150,000.00');
});

it('refuses to take a discount back in a void\'s pass with no user, never falling through to a bare reversal (F2.3 review M3)', function (): void {
    ['pema' => $pema, 'charge' => $charge] = pdlSchool();
    pdlPay($pema, 142_500, '2026-03-20');
    $discount = pdlDiscount($charge);
    $journal = app(SourceJournals::class)->journal(AdjustmentJournal::SOURCE_TYPE, $discount->id, AdjustmentJournal::EVENT);
    $post = new ReflectionMethod(VoidPayment::class, 'post');

    // post() takes its user as a string (simplify pass 1): a pass with no user is refused before anything posts.
    expect(fn () => $post->invoke(app(VoidPayment::class), [new Reversal($journal ?? throw new LogicException('The discount has its journal.'), 'reversed', discount: $discount, on: CarbonImmutable::parse('2026-03-20'))], 'Bounced', null))
        ->toThrow(TypeError::class);
    expect(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-03-20', 'given']])
        ->and(pdlReversedOn($discount))->toBeNull();
});

it('lets a principal whose custom role holds fees.payment.void but neither fees.charge.adjust nor fees.cancellation.approve void the payment, the discount reversed with it', function (): void {
    ['pema' => $pema, 'charge' => $charge] = pdlSchool();
    $cheque = pdlPay($pema, 142_500, '2026-03-20');
    // The next school day: only fees.payment.void may void it (D20).
    Carbon::setTestNow('2026-11-16 10:00:00');
    $voider = User::factory()->create();
    Auth::guard('web')->setUser($voider);
    app()->instance(AccessContext::class, new AccessContext($voider->id, [], null, [], null, app(PermissionRegistry::class), ['fees.payment.void'], staff: true));

    app(VoidPayment::class)->handle($cheque, 'Bounced');

    expect(pdlDiscounts($charge)[1] ?? null)->toBe(['Nu. 7,500.00', '2026-03-20', 'taken back'])
        ->and(pdlOwed($charge))->toBe('Nu. 150,000.00');
});

it('settles nothing for a leaver whose year is paid and its discount earned: nothing is owed, so no request and no listing (F2.3 review I2)', function (): void {
    $fixture = pdlSchool();
    ['pema' => $pema, 'charge' => $charge] = $fixture;
    pdlPay($pema, 142_500, '2026-03-20');

    // She leaves on 10 September. What she paid is not refunded (D22), and nothing is owed: the discount counts as
    // settling the charge, so there is nothing to cancel, no request for the principal, and the discount stays.
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-09-10'], Student::query()->findOrFail($pema->student_id));
    $fe = FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole();
    expect(NeedsAttention::leavers())->toBe([])
        ->and(app(SettleLeaver::class)->handle($fe, 'Left on 10 September'))->toBe(0)
        ->and(FeeAdjustmentRequest::query()->exists())->toBeFalse()
        ->and(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-03-20', 'given']])
        ->and(FeeChargeAdjustment::query()->where('fee_charge_id', $charge->id)->where('kind', AdjustmentKind::Cancellation)->exists())->toBeFalse()
        ->and(pdlOwed($charge))->toBe('Nu. 0.00')
        ->and(pdlAdvance($pema))->toBe('Nu. 0.00');
    DepositReleases::assertTied($pema->student_id);
});

it('lists nothing on the Away list for a returning student whose year is paid with its discount, and holds no month close (F2.3 review I2)', function (): void {
    $fixture = pdlSchool();
    ['pema' => $pema, 'charge' => $charge] = $fixture;
    pdlPay($pema, 142_500, '2026-03-20');
    $student = Student::query()->findOrFail($pema->student_id);
    $section = Enrolment::query()->with('placements.section')->findOrFail($pema->id)->placements->sortBy('starts_on')->first()->section ?? throw new LogicException('not placed');

    // Away from 10 April, back on 6 July, never settled.
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-04-10'], $student);
    app(ReadmitStudent::class)->handle($student->refresh(), $section, CarbonImmutable::parse('2026-07-06'));
    $fe = FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole();
    $awayCheck = array_values(array_filter(app(FeesCloseChecks::class)->forMonth(CarbonImmutable::parse('2026-04-01')), fn (CloseCheckResult $r): bool => $r->name === FeesCloseChecks::AWAY_WAITING));

    expect(NeedsAttention::away())->toBe([])
        ->and(NeedsAttention::awaitingSettlement())->toBe([])
        ->and($awayCheck[0]->passed)->toBeTrue()
        ->and(app(SettleAwayMonths::class)->handle($fe, 'Away May and June'))->toBe(0)
        ->and(FeeAdjustmentRequest::query()->exists())->toBeFalse()
        ->and(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-03-20', 'given']])
        ->and(pdlOwed($charge))->toBe('Nu. 0.00');
});

it('refuses as stale a write-off asked before the family paid in time: the discount stays and nothing is owed (ruling C-17, overturns R185)', function (): void {
    $fixture = pdlSchool();
    ['pema' => $pema, 'charge' => $charge] = $fixture;
    // 12 March: Nu. 5,000 asked while Nu. 1,50,000 is owed. 20 March: the family pays the net price in time.
    Carbon::setTestNow('2026-03-12 10:00:00');
    app(RequestWriteOff::class)->handle($charge, Money::ngultrum(5_000), 'Hardship');
    Carbon::setTestNow('2026-03-20 10:00:00');
    pdlPay($pema, 142_500, '2026-03-20');
    expect(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-03-20', 'given']]);
    $journals = DB::table('journals')->count();

    // 25 March: the old request is approved. Nothing is owed, so it is stale; nothing is taken back or written off.
    Carbon::setTestNow('2026-03-25 10:00:00');
    expect(refusedWith(fn () => pdlApprove($fixture, $charge)))->toBe('decision|fees.adjustment.stale')
        ->and(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-03-20', 'given']])
        ->and(pdlOwed($charge))->toBe('Nu. 0.00')
        ->and(FeeChargeAdjustment::query()->where('fee_charge_id', $charge->id)->where('kind', AdjustmentKind::WriteOff)->exists())->toBeFalse()
        ->and(DB::table('journals')->count())->toBe($journals);
    DepositReleases::assertTied($pema->student_id);
});

it('writes off what is still owed when only part was paid in time, and a charge with a write-off in force earns nothing afterwards', function (): void {
    $fixture = pdlSchool();
    ['pema' => $pema, 'charge' => $charge] = $fixture;
    Carbon::setTestNow('2026-03-12 10:00:00');
    app(RequestWriteOff::class)->handle($charge, Money::ngultrum(5_000), 'Hardship');
    Carbon::setTestNow('2026-03-20 10:00:00');
    pdlPay($pema, 100_000, '2026-03-20');
    Carbon::setTestNow('2026-03-25 10:00:00');
    pdlApprove($fixture, $charge);
    expect(pdlDiscounts($charge))->toBe([])
        ->and(pdlOwed($charge))->toBe('Nu. 45,000.00');

    // Ended by the write-off: paying the rest in time gives nothing.
    Carbon::setTestNow('2026-03-30 10:00:00');
    pdlPay($pema, 45_000, '2026-03-30');
    expect(pdlDiscounts($charge))->toBe([])
        ->and(pdlOwed($charge))->toBe('Nu. 0.00')
        ->and(pdlAdvance($pema))->toBe('Nu. 0.00');
    DepositReleases::assertTied($pema->student_id);
});

it('dates the reversal of a release by hand today, in an open month', function (): void {
    ['pema' => $pema, 'charge' => $charge] = pdlSchool();
    pdlPay($pema, 142_500, '2026-03-20');

    app(ReleaseAllocation::class)->handle(FeeAllocation::query()->where('fee_charge_id', $charge->id)->sole(), 'Put on the wrong child');

    expect(pdlReversedOn(pdlDiscount($charge)))->toBe('2026-11-15');
});

it('keeps it through a leaving and a return when the year was paid in time: nothing settled, nothing re-issued (F2.3 review I2)', function (): void {
    $fixture = pdlSchool();
    ['pema' => $pema, 'charge' => $charge, 'section' => $section] = $fixture;
    pdlPay($pema, 142_500, '2026-03-20');
    // Left on 10 September: the settlement finds nothing owed (the discount counts), so it asks nothing.
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-09-10'], Student::query()->findOrFail($pema->student_id));
    expect(app(SettleLeaver::class)->handle(FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole(), 'Left on 10 September'))->toBe(0);

    // Back on 20 September: there is nothing to re-issue, and the discount given on 20 March stands.
    app(ReadmitStudent::class)->handle(Student::query()->findOrFail($pema->student_id), $section, CarbonImmutable::parse('2026-09-20'));
    expect(fn () => app(ReissueCancelledMonths::class)->handle(FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole(), CarbonImmutable::parse('2026-09-01'), 'Came back'))
        ->toThrow(FieldError::class, 'fees.reissue.nothing');
    expect(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-03-20', 'given']])
        ->and(pdlOwed($charge))->toBe('Nu. 0.00');
    DepositReleases::assertTied($pema->student_id);
});

it('gives the discount through a release of a security deposit whose fees part is paid in time (R162)', function (): void {
    $fixture = pdlSchool();
    ['pema' => $pema, 'charge' => $charge] = $fixture;
    app(RecordDeposit::class)->handle(new RecordDepositInput((string) Str::uuid7(), $pema->student_id, Money::ngultrum(150_000), CarbonImmutable::parse('2026-03-02'), PaymentMethod::BankTransfer, FeePayments::account(), 'BT-PDL-1'));
    // Released on 20 March, Nu. 1,42,500 of it to fees: received that day, in time.
    Carbon::setTestNow('2026-03-20 10:00:00');
    $release = app(RequestDepositRelease::class)->handle($pema->student_id, Money::ngultrum(7_500), Money::zero(), Money::ngultrum(142_500), 'Paid from the deposit');
    pdlAsPrincipal($fixture, fn () => app(ApproveDepositRelease::class)->handle($release));

    expect(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-03-20', 'given']])->and(pdlOwed($charge))->toBe('Nu. 0.00');
});

it('gives the discount in an ad hoc charge\'s advance pass, by the day the held money was received (R162)', function (): void {
    ['pema' => $pema, 'charge' => $charge] = pdlSchool();
    // Nu. 1,42,500 received on 20 March, all kept in advance by the clerk.
    pdlPay($pema, 142_500, '2026-03-20', []);
    expect(pdlOwed($charge))->toBe('Nu. 150,000.00');

    app(AddAdHocCharge::class)->handle($pema->student_id, $pema->id, FeeDues::head('TUI')->id, Money::ngultrum(1_000), CarbonImmutable::parse('2026-11-30'), 'Lost library book');

    expect(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-11-15', 'given']])->and(pdlOwed($charge))->toBe('Nu. 0.00');
});

it('gives the discount when an opening credit, received on the switch-over date, is applied to the charge (R162)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'year' => $year, 'section' => $section] = FeeDues::school(publish: false);
    $draft = FeeScheduleVersion::query()->where('academic_year_id', $year->id)->with('terms')->sole();
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'), [['head_id' => FeeDues::head('TUI')->id, 'class_id' => null, 'amount' => Money::ngultrum(12_500)]],
        [...$draft->rates(), 'annual' => '0.05'], ['annual' => 30]);
    app(SaveSetting::class)->handle('fees.default_plan', 'annual');
    ActsInSchool::signedIn($school, $accountant);
    $pema = FeeEnrolments::enrol($section);
    app(RecordOpeningCredit::class)->handle($pema->student_id, Money::ngultrum(142_500), $pema->id);

    FeeDues::generate($pema, '2026-03-01');

    expect(pdlDiscounts(pdlCharge($pema)))->toBe([['Nu. 7,500.00', '2026-03-01', 'given']])->and(pdlOwed(pdlCharge($pema)))->toBe('Nu. 0.00');
});

it('keeps the receivable and advance ties at nothing after every step', function (): void {
    $fixture = pdlSchool();
    ['pema' => $pema, 'charge' => $charge] = $fixture;
    $steps = [
        fn () => pdlPay($pema, 5_000, '2026-04-05'),
        fn () => pdlPay($pema, 150_000, '2026-03-25'),
        fn () => app(VoidPayment::class)->handle(FeePayment::query()->where('received_on', '2026-04-05')->sole(), 'Bounced'),
        fn () => app(ReleaseAllocation::class)->handle(Outstanding::allocationsInForce()->where('fee_allocations.fee_charge_id', $charge->id)->firstOrFail(), 'Wrong child'),
        fn () => app(ApplyAdvance::class)->handle($pema->student_id, CarbonImmutable::parse('2026-11-15')),
        fn () => app(VoidPayment::class)->handle(FeePayment::query()->where('received_on', '2026-03-25')->sole(), 'Bounced'),
    ];
    foreach ($steps as $step) {
        $step();
        DepositReleases::assertTied($pema->student_id);
    }
    expect(pdlOwed($charge))->toBe('Nu. 150,000.00');
});

it('serialises a void and a new payment of one student: the discount ends given or not given, and the charge within its amount', function (): void {
    FeeRace::run(function (FeeRace $r): void {
        $pema = $r->enrolment('Pema');
        // March at Nu. 14,000 issued with an offer of Nu. 700 by 31 March; Nu. 13,300 received on 20 March earns it.
        $charge = FeeCharge::factory()->create([
            'enrolment_id' => $pema->id, 'student_id' => $pema->student_id, 'fee_head_id' => $r->tuition->id, 'source' => ChargeSource::Schedule, 'basis' => FeeBasis::Plan,
            'covers_from' => '2026-03-01', 'covers_to' => '2026-03-31', 'months' => 1, 'fee_plan_instalment_id' => $r->march->id,
            'fee_schedule_line_id' => FeeScheduleLine::query()->sole()->id, 'unit_amount' => Money::ngultrum(14_000), 'amount' => Money::ngultrum(14_000),
            'issued_on' => '2026-03-01', 'due_on' => '2026-03-10', 'description' => 'Tuition, March 2026',
            'plan_discount_amount' => Money::ngultrum(700), 'plan_discount_rate' => '0.050000', 'plan_discount_by' => '2026-03-31',
        ]);
        $cheque = app(RecordPayment::class)->handle(new RecordPaymentInput((string) Str::uuid7(), CarbonImmutable::parse('2026-03-20'), PaymentMethod::Mbob, LedgerChart::account('1100')->id, 'MB-PDL-RACE', null, null,
            [new PaymentLineInput($pema->student_id, Money::ngultrum(13_300))]));
        expect(pdlDiscounts($charge))->toBe([['Nu. 700.00', '2026-03-20', 'given']]);
        $fe = FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole();

        // Another clerk records Nu. 13,300 in cash for Pema received on 25 March, as RecordPayment does: her fee
        // enrolment locked, then the payment and its line; March is settled, so all of it is advance. Not committed.
        $holder = RaceHolder::start('fees_void_against_payment_holder', <<<'PHP'
            $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
            $pdo->prepare("insert into fee_payments (id, school_id, receipt_no, received_on, entry_date, method, deposit_account_id, amount, recorded_by_user_id, recorded_at, payload_hash, created_at, updated_at) values (?, ?, 'RCT-2026-000901', '2026-03-25', '2026-03-25', 'cash', ?, 1330000, ?, now(), 'other', now(), now())")
                ->execute([$c['payment'], $c['school'], $c['cash'], $c['user']]);
            $pdo->prepare("insert into fee_payment_lines (id, school_id, fee_payment_id, student_id, amount, created_at, updated_at) values (?, ?, ?, ?, 1330000, now(), now())")
                ->execute([$c['line'], $c['school'], $c['payment'], $c['student']]);
            echo 'paying';
            PHP, ['school' => $r->school->id, 'fee_enrolment' => $fe->id, 'payment' => (string) Str::uuid7(), 'line' => (string) Str::uuid7(),
            'cash' => LedgerChart::account('1010')->id, 'user' => $r->user->id, 'student' => $pema->student_id]);

        $started = microtime(true);
        app(VoidPayment::class)->handle($cheque, 'Bounced');
        $waited = microtime(true) - $started;

        // The void waited for the other payment, then found its money in advance: the in-time money on March is gone,
        // so the discount is taken back, and the charge is owed in full, within its amount.
        $facts = Outstanding::planDiscountFacts([$charge->id])[$charge->id];
        expect($holder->output())->toBe('paying')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($facts->discounted)->toBe($facts->shouldBeInForce())
            ->and(pdlDiscounts($charge))->toBe([['Nu. 700.00', '2026-03-20', 'given'], ['Nu. 700.00', '2026-03-20', 'taken back']])
            ->and(Outstanding::ofCharge($charge)->format())->toBe('Nu. 14,000.00')
            ->and($facts->allocated->plus($facts->otherAdjustments)->compare($facts->amount))->toBeLessThanOrEqual(0);
    });
});

it('labels a discount taken back on the report "Concessions, refunds and write-offs": no row or total prints a raw key (final review C, B1)', function (): void {
    ['pema' => $pema] = pdlSchool();
    $cheque = pdlPay($pema, 142_500, '2026-03-20');
    app(VoidPayment::class)->handle($cheque, 'Bounced');

    $rows = [...app(ReportRegistry::class)->get(FeeReports::ADJUSTMENTS)->rows(['from' => '2026-03-01', 'to' => '2026-11-30'])];
    $kinds = array_values(array_filter(array_map(fn (array $row): mixed => $row['kind'] ?? null, $rows), 'is_string'));
    expect($kinds)->toContain('Discount for paying in time')->toContain('Discount for paying in time taken back')
        ->and(array_filter($kinds, fn (string $kind): bool => str_starts_with($kind, 'fees.')))->toBe([]);

    // Every kind the report can build has its label: each adjustment kind, given and reversed, and each refund event.
    $built = [...array_merge(...array_map(fn (AdjustmentKind $kind): array => [$kind->value, $kind->value.'_reversed'], AdjustmentKind::cases())),
        'refund_requested', 'refund_approved', 'refund_rejected', 'refund_paid', 'refund_voided'];
    expect(array_values(array_filter($built, fn (string $kind): bool => ! Lang::has('fees.reports.adjustments.'.$kind))))->toBe([]);
});

it('caps a release\'s fees part at what in-time deposit money may settle while the offer is live, so no deposit money lands in fee advance (final review A, N1; review B, M12)', function (): void {
    $fixture = pdlSchool();
    ['pema' => $pema, 'charge' => $charge] = $fixture;
    app(RecordDeposit::class)->handle(new RecordDepositInput((string) Str::uuid7(), $pema->student_id, Money::ngultrum(12_500), CarbonImmutable::parse('2026-03-02'), PaymentMethod::BankTransfer, FeePayments::account(), 'BT-PDL-N1'));
    Carbon::setTestNow('2026-03-05 10:00:00');
    pdlPay($pema, 135_000, '2026-03-05');

    // 20 March: Nu. 15,000 is owed at full price, but Nu. 7,500 settles it with the discount.
    Carbon::setTestNow('2026-03-20 10:00:00');
    $today = CarbonImmutable::parse('2026-03-20');
    expect(pdlOwed($charge))->toBe('Nu. 15,000.00')
        ->and(Outstanding::owedNow([$pema->student_id], $today)[$pema->student_id]->format())->toBe('Nu. 7,500.00')
        ->and(refusedWith(fn () => app(RequestDepositRelease::class)->handle($pema->student_id, Money::zero(), Money::zero(), Money::ngultrum(12_500), 'Used for fees')))
        ->toBe('fees_amount|fees.deposit.release.more_than_owed');

    $release = app(RequestDepositRelease::class)->handle($pema->student_id, Money::ngultrum(5_000), Money::zero(), Money::ngultrum(7_500), 'Used for fees');
    pdlAsPrincipal($fixture, fn () => app(ApproveDepositRelease::class)->handle($release));
    expect(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-03-20', 'given']])
        ->and(pdlOwed($charge))->toBe('Nu. 0.00')
        ->and(pdlAdvance($pema))->toBe('Nu. 0.00');
    DepositReleases::assertTied($pema->student_id);
});

// Ledger m41 and m46 (final reviews B and A): the take-back paths traced by hand, now run.

it('takes the discount back on today when the month it was given in is closed at the void', function (): void {
    $fixture = pdlSchool();
    ['pema' => $pema, 'charge' => $charge] = $fixture;
    $cheque = pdlPay($pema, 142_500, '2026-03-20');
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole());

    pdlAsPrincipal($fixture, fn () => app(VoidPayment::class)->handle($cheque, 'Bounced'));

    expect(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-03-20', 'given'], ['Nu. 7,500.00', '2026-11-15', 'taken back']])
        ->and(pdlReversedOn(pdlDiscount($charge)))->toBe('2026-11-15')
        ->and(pdlOwed($charge))->toBe('Nu. 150,000.00');
    DepositReleases::assertTied($pema->student_id);
});

it('moves the surplus of two in-time payments back newest first at the void of late money, in the documented lock order', function (): void {
    $fixture = pdlSchool();
    ['pema' => $pema, 'charge' => $charge] = $fixture;
    $late = pdlPay($pema, 5_000, '2026-04-05');
    // In time, while the late money stands: Nu. 1,00,000 and then Nu. 45,000 of Nu. 50,000 placed (R172).
    pdlPay($pema, 100_000, '2026-03-20');
    pdlPay($pema, 50_000, '2026-03-25');
    expect(pdlPlacedOn($charge))->toBe([['Nu. 5,000.00', '2026-04-05'], ['Nu. 100,000.00', '2026-03-20'], ['Nu. 45,000.00', '2026-03-25']]);

    $locks = LockOrder::record(fn () => pdlAsPrincipal($fixture, fn () => app(VoidPayment::class)->handle($late, 'Bounced')));

    // The newest (Nu. 45,000) released and Nu. 42,500 of it put back; the older Nu. 1,00,000 stands.
    expect(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-04-05', 'given']])
        ->and(array_map(fn (array $placed): string => $placed[0], pdlPlacedOn($charge)))->toBe(['Nu. 100,000.00', 'Nu. 42,500.00'])
        ->and(pdlOwed($charge))->toBe('Nu. 0.00')
        ->and(pdlAdvance($pema))->toBe('Nu. 7,500.00')
        ->and(AuditEvent::query()->where('action', SettlePlanDiscount::SURPLUS_MOVED)->sole()->after)->toMatchArray(['released' => 4_500_000, 'put_back' => 4_250_000])
        // Design 5.5: the student, the fee enrolments, then the payments (the voided one and those the surplus move
        // takes money from) in one id-sorted lock, before any month.
        ->and(array_slice($locks, 0, 3))->toBe(['students key share', 'fee_enrolments update', 'fee_payments update']);
    DepositReleases::assertTied($pema->student_id);
});

it('takes both discounts back in one void of a payment for two children', function (): void {
    $fixture = pdlSchool();
    ['pema' => $pema, 'charge' => $charge, 'section' => $section] = $fixture;
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-03-01');
    $both = FeePayments::record([[$pema->student_id, 142_500], [$karma->student_id, 142_500]], on: '2026-03-20', ref: 'MB-PDL-SIB');
    expect(pdlDiscounts(pdlCharge($karma)))->toBe([['Nu. 7,500.00', '2026-03-20', 'given']]);

    pdlAsPrincipal($fixture, fn () => app(VoidPayment::class)->handle($both, 'Bounced'));

    foreach ([$charge, pdlCharge($karma)] as $one) {
        expect(pdlDiscounts($one))->toBe([['Nu. 7,500.00', '2026-03-20', 'given'], ['Nu. 7,500.00', '2026-03-20', 'taken back']])
            ->and(pdlOwed($one))->toBe('Nu. 150,000.00');
    }
    DepositReleases::assertTied($pema->student_id);
    DepositReleases::assertTied($karma->student_id);
});

it('takes the discount back on the release\'s own day when a release whose fees part earned it is voided', function (): void {
    $fixture = pdlSchool();
    ['pema' => $pema, 'charge' => $charge] = $fixture;
    app(RecordDeposit::class)->handle(new RecordDepositInput((string) Str::uuid7(), $pema->student_id, Money::ngultrum(150_000), CarbonImmutable::parse('2026-03-02'), PaymentMethod::BankTransfer, FeePayments::account(), 'BT-PDL-M46'));
    Carbon::setTestNow('2026-03-20 10:00:00');
    $release = app(RequestDepositRelease::class)->handle($pema->student_id, Money::ngultrum(7_500), Money::zero(), Money::ngultrum(142_500), 'Paid from the deposit');
    pdlAsPrincipal($fixture, fn () => app(ApproveDepositRelease::class)->handle($release));

    Carbon::setTestNow('2026-11-15 10:00:00');
    pdlAsPrincipal($fixture, fn () => app(VoidDepositRelease::class)->handle($release, 'Asked by mistake'));

    expect(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-03-20', 'given'], ['Nu. 7,500.00', '2026-03-20', 'taken back']])
        ->and(pdlOwed($charge))->toBe('Nu. 150,000.00')
        ->and(DepositsHeld::perStudent()[$pema->student_id]->format())->toBe('Nu. 150,000.00');
    DepositReleases::assertTied($pema->student_id);
});

it('moves the surplus and gives the discount on today when the month the in-time money was booked in is closed at the void', function (): void {
    Carbon::setTestNow('2026-04-28 10:00:00');
    $fixture = pdlSchool();
    ['pema' => $pema, 'charge' => $charge] = $fixture;
    $late = pdlPay($pema, 5_000, '2026-04-28');
    Carbon::setTestNow('2026-05-03 10:00:00');
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole());
    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(150_000))], on: '2026-03-25', ref: 'MB-PDL-M46-0503', postOnToday: true);

    // April and May closed by 4 June, when the Nu. 5,000 bounces.
    Carbon::setTestNow('2026-06-04 10:00:00');
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-04-01')->sole());
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-05-01')->sole());
    pdlAsPrincipal($fixture, fn () => app(VoidPayment::class)->handle($late, 'Bounced'));

    expect(pdlDiscounts($charge))->toBe([['Nu. 7,500.00', '2026-06-04', 'given']])
        ->and(pdlPlacedOn($charge))->toBe([['Nu. 142,500.00', '2026-06-04']])
        ->and(pdlOwed($charge))->toBe('Nu. 0.00')
        ->and(pdlAdvance($pema))->toBe('Nu. 7,500.00');
    DepositReleases::assertTied($pema->student_id);
});

it('says beside "Owed now" on the release form and the principal\'s row that it is the price with a live plan discount, so it does not read against the fees tab\'s full price (ledger m62)', function (): void {
    $fixture = pdlSchool();
    ['pema' => $pema] = $fixture;
    app(RecordDeposit::class)->handle(new RecordDepositInput((string) Str::uuid7(), $pema->student_id, Money::ngultrum(12_500), CarbonImmutable::parse('2026-03-02'), PaymentMethod::BankTransfer, FeePayments::account(), 'BT-PDL-M62'));
    Carbon::setTestNow('2026-03-05 10:00:00');
    $student = Student::query()->findOrFail($pema->student_id);
    $hint = (string) __('fees.deposit.owed_now_offer', ['offer' => PlanDiscountOffers::text(Money::ngultrum(7_500), CarbonImmutable::parse('2026-03-31'))]);
    expect($hint)->toBe('That is with the plan discount, if paid in time: Nu. 7,500.00 less if paid by 31 Mar 2026');

    // The fees tab shows the full Nu. 1,50,000 with the offer beside it; the release form's figure is the net price, said so.
    Livewire::test(StudentFees::class, ['student' => $student])->call('openRelease')
        ->assertSee(__('fees.student.release.owed', ['amount' => 'Nu. 142,500.00']))->assertSee($hint);
    DepositReleases::ask($student->id, 12_500, 0, 0);
    ActsInSchool::signedIn($fixture['school'], $fixture['principal']);
    Livewire::test(DepositReleaseApprovals::class)->assertSee('Nu. 142,500.00')->assertSee($hint);

    // Once the last day has passed, owed now is the full price and nothing is said.
    Carbon::setTestNow('2026-04-02 10:00:00');
    Livewire::test(DepositReleaseApprovals::class)->assertSee('Nu. 150,000.00')->assertDontSee('That is with the plan discount');
    ActsInSchool::signedIn($fixture['school'], $fixture['accountant']);
    Livewire::test(StudentFees::class, ['student' => $student])->call('openRelease')
        ->assertSee(__('fees.student.release.owed', ['amount' => 'Nu. 150,000.00']))->assertDontSee('That is with the plan discount');
});
