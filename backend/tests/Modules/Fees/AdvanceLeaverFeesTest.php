<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\ReissueCancelledMonths;
use App\Modules\Fees\Actions\RejectAdjustmentRequest;
use App\Modules\Fees\Actions\SettleAwayMonths;
use App\Modules\Fees\Actions\SettleLeaver;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\LeaverChargedThrough;
use App\Modules\Fees\Ledger\FeesCloseChecks;
use App\Modules\Fees\Livewire\NeedsAttention\Leavers;
use App\Modules\Fees\Livewire\NeedsAttention\Readmitted;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\Queries\LeaverCharges;
use App\Modules\Fees\Queries\NeedsAttention;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\People\Actions\CancelLeavingDay;
use App\Modules\People\Actions\ReadmitStudent;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeCancellations;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;

/*
 * Fees for a leaving day recorded in advance (the accountant, 2026-12-21). From the moment the day is recorded the
 * student is billed, listed and settled as a leaver, though still attending: months not yet issued after the month
 * they are charged through are not issued, unpaid ones already issued are cancelled by the settlement, paid ones
 * stay. A day changed or cancelled is followed: months not yet issued come by the normal generation, and a settlement
 * already made is undone by accounts from Needs attention. The office records, changes and cancels the day (the school
 * admin here, who holds no fees permission); accounts settle.
 *
 * Tuition Nu. 12,500 a month, fee months March 2026 to February 2027, half-years March to August and September to
 * February; the academic year ends on 15 December. Today is 10 June 2026. ledger:verify runs after every test.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-06-10 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * @param  array<string, string>  $rates
 * @param  array<string, int>  $days
 * @return array{school: School, accountant: User, principal: User, admin: User, year: AcademicYear, section: Section}
 */
function alfSchool(string $plan, LeaverChargedThrough $rule = LeaverChargedThrough::Month, array $rates = [], array $days = []): array
{
    $fixture = FeeDues::school(publish: false);
    $draft = FeeScheduleVersion::query()->where('academic_year_id', $fixture['year']->id)->with('terms')->sole();
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'),
        [['head_id' => FeeDues::head('TUI')->id, 'class_id' => null, 'amount' => Money::ngultrum(12_500)]], [...$draft->rates(), ...$rates], $days);
    app(SaveSetting::class)->handle('fees.default_plan', $plan);
    app(SaveSetting::class)->handle(LeaverChargedThrough::SETTING, $rule->value);
    $principal = FeeConcessions::userWith($fixture['school'], Role::Principal);
    $admin = FeeConcessions::userWith($fixture['school'], Role::SchoolAdmin);
    ActsInSchool::signedIn($fixture['school'], $fixture['accountant']);

    return [...$fixture, 'principal' => $principal, 'admin' => $admin];
}

/**
 * The office's part, by the school admin (no fees permission): $act, then the accountant signed in again.
 *
 * @param  array{school: School, accountant: User, admin: User}  $fixture
 * @param  Closure(): mixed  $act
 */
function alfOffice(array $fixture, Closure $act): void
{
    FeeConcessions::decideAs($fixture['school'], $fixture['admin'], $fixture['accountant'], $act);
}

/**
 * The office records (or changes to) the leaving day $on for $enrolment's student.
 *
 * @param  array{school: School, accountant: User, admin: User}  $fixture
 */
function alfLeaving(array $fixture, Enrolment $enrolment, string $on): FeeEnrolment
{
    alfOffice($fixture, fn () => app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => $on], Student::query()->findOrFail($enrolment->student_id)));

    return FeeEnrolments::ensure($enrolment->refresh());
}

/** @param  array{school: School, accountant: User, admin: User}  $fixture */
function alfCancelLeaving(array $fixture, Enrolment $enrolment): void
{
    alfOffice($fixture, fn () => app(CancelLeavingDay::class)->handle(Student::query()->findOrFail($enrolment->student_id)));
}

/**
 * $fe settled by the accountant, and each request it wrote approved by the principal.
 *
 * @param  array{school: School, principal: User, accountant: User}  $fixture
 */
function alfSettle(array $fixture, FeeEnrolment $fe): int
{
    $made = app(SettleLeaver::class)->handle($fe, 'Leaving the school');
    foreach (FeeAdjustmentRequest::query()->where('status', AdjustmentRequestStatus::Submitted)->orderBy('id')->get() as $request) {
        FeeCancellations::approve($fixture['school'], $request, $fixture['principal'], $fixture['accountant']);
    }

    return $made;
}

/** @return list<string> the first month of each of $enrolment's charges, in order */
function alfMonths(Enrolment $enrolment): array
{
    return array_values(FeeCharge::query()->where('enrolment_id', $enrolment->id)->orderBy('covers_from')->get()
        ->map(fn (FeeCharge $charge): string => (string) $charge->covers_from?->toDateString())->all());
}

/**
 * The settlement's cancellations in force on $enrolment's charges as [amount, leaving from, left on].
 *
 * @return list<array{string, string|null, string|null}>
 */
function alfMarks(Enrolment $enrolment): array
{
    return array_values(LeaverCharges::marks()->whereIn('fee_charge_adjustments.fee_charge_id', FeeCharge::query()->where('enrolment_id', $enrolment->id)->select('id'))
        ->orderBy('fee_charge_adjustments.leaving_from')->orderBy('fee_charge_adjustments.id')->get()
        ->map(fn (FeeChargeAdjustment $a): array => [$a->amount->format(), $a->leaving_from?->toDateString(), $a->left_on?->toDateString()])->all());
}

/**
 * What $enrolment owes on its charges, and what the books say the student owes (fees receivable): one figure twice.
 *
 * @return array{string, string}
 */
function alfOwed(Enrolment $enrolment): array
{
    return [
        Money::sum(FeeCharge::query()->where('enrolment_id', $enrolment->id)->get()->map(fn (FeeCharge $charge): Money => Outstanding::ofCharge($charge))->values()->all())->format(),
        app(PartyBalances::class)->balance('fees.receivable', PartyKind::Student, $enrolment->student_id)->format(),
    ];
}

/** @return array{bool, bool} whether $fe is on the leavers' list, and on the re-admitted list */
function alfListed(FeeEnrolment $fe): array
{
    return [in_array($fe->id, NeedsAttention::leavers(), true), isset(NeedsAttention::readmitted()[$fe->id])];
}

function alfStatus(Enrolment $enrolment): string
{
    $stored = Enrolment::query()->findOrFail($enrolment->id);

    return Student::query()->findOrFail($enrolment->student_id)->status->value.'|'.$stored->status->value.'|'.$stored->leaving_on?->toDateString();
}

it('issues a monthly payer no month after the one they are charged through from the moment the day is recorded, and follows a change or a cancel', function (LeaverChargedThrough $rule, int $first, int $changed): void {
    $fixture = alfSchool('monthly', $rule);
    $pema = FeeEnrolments::enrol($fixture['section'], 'Pema');
    FeeDues::generate($pema, '2026-06-10');
    expect(alfMonths($pema))->toHaveCount(4);

    // Leaving on 14 July, recorded on 10 June: still attending, and billed as the leaver rule says (the runs below
    // are as of 31 December, when ten of the year's months have fallen due).
    $fe = alfLeaving($fixture, $pema, '2026-07-14');
    expect(alfStatus($pema))->toBe('active|active|2026-07-14');
    FeeDues::generate($pema, '2026-12-31');
    expect(alfMonths($pema))->toHaveCount($first)
        ->and(LeaverCharges::chargedThrough($pema->refresh())?->toDateString())->toBe($rule === LeaverChargedThrough::Month ? '2026-07-14' : '2026-08-31')
        // Nothing issued after it, so nothing to settle and nobody listed.
        ->and(alfListed($fe))->toBe([false, false])
        ->and(alfOwed($pema))->toBe([Money::ngultrum(12_500 * $first)->format(), Money::ngultrum(12_500 * $first)->format()]);

    // Moved to 20 September: the months that became due are issued by the normal run, once each.
    alfLeaving($fixture, $pema, '2026-09-20');
    FeeDues::generate($pema, '2026-12-31');
    FeeDues::generate($pema, '2026-12-31');
    expect(alfMonths($pema))->toHaveCount($changed)
        ->and(alfOwed($pema))->toBe([Money::ngultrum(12_500 * $changed)->format(), Money::ngultrum(12_500 * $changed)->format()]);

    // Cancelled: every month that has fallen due by the end of December, each once.
    alfCancelLeaving($fixture, $pema);
    FeeDues::generate($pema, '2026-12-31');
    expect(alfMonths($pema))->toBe(['2026-03-01', '2026-04-01', '2026-05-01', '2026-06-01', '2026-07-01', '2026-08-01', '2026-09-01', '2026-10-01', '2026-11-01', '2026-12-01'])
        ->and(alfOwed($pema))->toBe(['Nu. 125,000.00', 'Nu. 125,000.00'])
        ->and(alfListed($fe))->toBe([false, false])
        ->and(alfMarks($pema))->toBe([]);
})->with([
    'the month rule' => [LeaverChargedThrough::Month, 5, 7],
    'the half-year rule' => [LeaverChargedThrough::HalfYear, 6, 10],
]);

it('settles a yearly payer who paid nothing from the day it is recorded, then follows a change and a cancel through Needs attention', function (LeaverChargedThrough $rule, string $kept, ?array $mark, string $keptLater, ?array $markLater): void {
    $fixture = alfSchool('annual', $rule);
    $pema = FeeEnrolments::enrol($fixture['section'], 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    expect(alfOwed($pema))->toBe(['Nu. 150,000.00', 'Nu. 150,000.00']);

    // Recorded on 10 June for 14 July: listed at once as leaving, and settled as any leaver.
    $fe = alfLeaving($fixture, $pema, '2026-07-14');
    expect(alfListed($fe))->toBe([true, false]);
    Livewire::test(Leavers::class)->assertSee('Pema Dorji')->assertSee(__('fees.attention.leaving_on', ['day' => '14 Jul 2026']));
    expect(alfSettle($fixture, $fe))->toBe(1)
        ->and(alfMarks($pema))->toBe($mark === null ? [] : [$mark])
        ->and(alfOwed($pema))->toBe([$kept, $kept])
        // Settled and still attending: on no list, and not taken for a student who came back.
        ->and(alfListed($fe))->toBe([false, false])
        ->and(NeedsAttention::away())->toBe([])
        ->and(alfStatus($pema))->toBe('active|active|2026-07-14')
        ->and(alfSettle($fixture, $fe))->toBe(0);

    // The office moves the day to 20 September. Nothing of fees is written by that; the leaver is listed again.
    $journals = fn (): int => (int) DB::table('journals')->count();
    $before = $journals();
    alfLeaving($fixture, $pema, '2026-09-20');
    expect($journals())->toBe($before)
        ->and(alfOwed($pema))->toBe([$kept, $kept])
        ->and(alfListed($fe))->toBe([true, false]);
    // The row says what happened and what to do.
    Livewire::test(Leavers::class)->assertSee(__('fees.attention.leaving_on', ['day' => '20 Sep 2026']))->assertSee(__('fees.attention.day_changed'));
    // Settling again undoes the first settlement and settles for the day that stands: never both.
    alfSettle($fixture, $fe);
    expect(alfMarks($pema))->toBe($markLater === null ? [] : [$markLater])
        ->and(alfOwed($pema))->toBe([$keptLater, $keptLater])
        ->and(alfListed($fe))->toBe([false, false]);

    // The office cancels the day: the student stays, and the months cancelled are charged again from the list of
    // students who are back.
    alfCancelLeaving($fixture, $pema);
    expect(alfStatus($pema))->toBe('active|active|')
        ->and(alfListed($fe))->toBe([false, $markLater !== null]);
    if ($markLater !== null) {
        Livewire::test(Readmitted::class)->assertSee('Pema Dorji')->assertSee(__('fees.attention.day_cancelled'));
        $back = NeedsAttention::readmitted()[$fe->id];
        expect([$back['back']->toDateString(), $back['away']])->toBe([$markLater[1], null])
            ->and(app(ReissueCancelledMonths::class)->handle($fe, $back['back'], 'Not leaving after all'))->toBe(1);
    }
    expect(alfMarks($pema))->toBe([])
        ->and(alfOwed($pema))->toBe(['Nu. 150,000.00', 'Nu. 150,000.00'])
        ->and(alfListed($fe))->toBe([false, false]);
})->with([
    // Charged through July: August to February (7 months) go. Then through September: October to February (5).
    'the month rule' => [LeaverChargedThrough::Month, 'Nu. 62,500.00', ['Nu. 87,500.00', '2026-08-01', '2026-07-14'], 'Nu. 87,500.00', ['Nu. 62,500.00', '2026-10-01', '2026-09-20']],
    // Charged through August: September to February go. Then through February: nothing goes.
    'the half-year rule' => [LeaverChargedThrough::HalfYear, 'Nu. 75,000.00', ['Nu. 75,000.00', '2026-09-01', '2026-07-14'], 'Nu. 150,000.00', null],
]);

it('keeps what a yearly payer paid: part paid, only the unpaid part of the later months is cancelled, and comes back when the day is cancelled', function (): void {
    $fixture = alfSchool('annual');
    $pema = FeeEnrolments::enrol($fixture['section'], 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(100_000))], on: '2026-03-20');

    // March to July kept (Nu. 62,500); Nu. 1,00,000 is paid, so the Nu. 50,000 still open is all of the later months.
    $fe = alfLeaving($fixture, $pema, '2026-07-14');
    expect(alfSettle($fixture, $fe))->toBe(1)
        // By amount, so the mark starts where the unpaid months do.
        ->and(alfMarks($pema))->toBe([['Nu. 50,000.00', '2026-11-01', '2026-07-14']])
        ->and(alfOwed($pema))->toBe(['Nu. 0.00', 'Nu. 0.00'])
        // Nothing paid moved: no advance, no refund.
        ->and(Outstanding::advancePerStudent())->toBe([]);

    alfCancelLeaving($fixture, $pema);
    expect(NeedsAttention::readmitted()[$fe->id]['back']->toDateString())->toBe('2026-11-01')
        ->and(app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-11-01'), 'Not leaving after all'))->toBe(1)
        ->and(alfOwed($pema))->toBe(['Nu. 50,000.00', 'Nu. 50,000.00'])
        ->and(Outstanding::advancePerStudent())->toBe([])
        ->and(alfListed($fe))->toBe([false, false]);
});

it('changes nothing for a yearly payer who paid the year in time: nothing cancelled, nothing refunded, the discount kept, through record, change and cancel', function (LeaverChargedThrough $rule): void {
    $fixture = alfSchool('annual', $rule, rates: ['annual' => '0.05'], days: ['annual' => 30]);
    $pema = FeeEnrolments::enrol($fixture['section'], 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    Carbon::setTestNow('2026-03-20 10:00:00');
    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(142_500))], on: '2026-03-20');
    Carbon::setTestNow('2026-06-10 10:00:00');
    $charge = FeeCharge::query()->where('enrolment_id', $pema->id)->sole();
    $state = fn (): array => [
        alfOwed($pema),
        FeeChargeAdjustment::query()->where('fee_charge_id', $charge->id)->orderBy('id')->get()->map(fn (FeeChargeAdjustment $a): string => $a->kind->value.' '.$a->amount->format())->all(),
        Outstanding::advancePerStudent(),
    ];
    $paid = [['Nu. 0.00', 'Nu. 0.00'], ['plan_discount Nu. 7,500.00'], []];
    expect($state())->toBe($paid);

    $fe = alfLeaving($fixture, $pema, '2026-07-14');
    expect(alfListed($fe))->toBe([false, false])->and(alfSettle($fixture, $fe))->toBe(0)->and($state())->toBe($paid);
    alfLeaving($fixture, $pema, '2026-09-20');
    expect(alfListed($fe))->toBe([false, false])->and(alfSettle($fixture, $fe))->toBe(0)->and($state())->toBe($paid);
    alfCancelLeaving($fixture, $pema);
    expect(alfListed($fe))->toBe([false, false])->and($state())->toBe($paid);
})->with([LeaverChargedThrough::Month, LeaverChargedThrough::HalfYear]);

it('settles an instalment already issued past the leaving month: unpaid, part paid and fully paid quarters', function (LeaverChargedThrough $rule, int $paid, ?string $cancelled, string $owed): void {
    $fixture = alfSchool('quarterly', $rule);
    $pema = FeeEnrolments::enrol($fixture['section'], 'Pema');
    // March to May and June to August are issued; the first quarter is paid.
    FeeDues::generate($pema, '2026-06-10');
    expect(alfMonths($pema))->toBe(['2026-03-01', '2026-06-01']);
    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(37_500 + $paid))], on: '2026-06-05');

    // Leaving on 20 June: under the month rule July and August go, as far as they are unpaid; under the half-year
    // rule the quarter is kept whole. No later quarter is issued either way.
    $fe = alfLeaving($fixture, $pema, '2026-06-20');
    expect(alfListed($fe)[0])->toBe($cancelled !== null)
        ->and(alfSettle($fixture, $fe))->toBe($cancelled === null ? 0 : 1)
        ->and(alfMarks($pema))->toBe($cancelled === null ? [] : [[$cancelled, '2026-07-01', '2026-06-20']])
        ->and(alfOwed($pema))->toBe([$owed, $owed])
        ->and(Outstanding::advancePerStudent())->toBe([]);
    FeeDues::generate($pema, '2026-12-31');
    expect(alfMonths($pema))->toBe(['2026-03-01', '2026-06-01']);

    // Cancelled: the quarter is owed in full again (less what was paid), and the later quarters come by the normal run.
    alfCancelLeaving($fixture, $pema);
    if ($cancelled !== null) {
        expect(app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-07-01'), 'Not leaving after all'))->toBe(1);
    }
    FeeDues::generate($pema, '2026-12-31');
    $all = Money::ngultrum(150_000 - 37_500 - $paid)->format();
    expect(alfMonths($pema))->toBe(['2026-03-01', '2026-06-01', '2026-09-01', '2026-12-01'])
        ->and(alfOwed($pema))->toBe([$all, $all])
        ->and(alfMarks($pema))->toBe([])
        ->and(alfListed($fe))->toBe([false, false]);
})->with([
    'unpaid, the month rule' => [LeaverChargedThrough::Month, 0, 'Nu. 25,000.00', 'Nu. 12,500.00'],
    'part paid, the month rule' => [LeaverChargedThrough::Month, 20_000, 'Nu. 17,500.00', 'Nu. 0.00'],
    'fully paid, the month rule' => [LeaverChargedThrough::Month, 37_500, null, 'Nu. 0.00'],
    'unpaid, the half-year rule' => [LeaverChargedThrough::HalfYear, 0, null, 'Nu. 37,500.00'],
    'part paid, the half-year rule' => [LeaverChargedThrough::HalfYear, 20_000, null, 'Nu. 17,500.00'],
    'fully paid, the half-year rule' => [LeaverChargedThrough::HalfYear, 37_500, null, 'Nu. 0.00'],
]);

it('puts a concession back as it was issued when a settled leaving day is cancelled', function (): void {
    $fixture = alfSchool('annual');
    $pema = FeeEnrolments::enrol($fixture['section'], 'Pema');
    FeeConcessions::approve($fixture['school'], FeeConcessions::propose($pema), $fixture['principal'], $fixture['accountant']);
    FeeDues::generate($pema, '2026-03-01');
    expect(alfOwed($pema))->toBe(['Nu. 112,500.00', 'Nu. 112,500.00']);

    // August to February go (Nu. 87,500 of the gross); the quarter off is kept on the five months that stay.
    $fe = alfLeaving($fixture, $pema, '2026-07-14');
    expect(alfSettle($fixture, $fe))->toBe(1)
        ->and(alfOwed($pema))->toBe(['Nu. 46,875.00', 'Nu. 46,875.00']);

    alfCancelLeaving($fixture, $pema);
    expect(app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-08-01'), 'Not leaving after all'))->toBe(1)
        ->and(alfOwed($pema))->toBe(['Nu. 112,500.00', 'Nu. 112,500.00'])
        ->and(AuditEvent::query()->where('action', ReissueCancelledMonths::UNSETTLED_AUDIT)->sole()->after)->toBe(['left_on' => ['2026-07-14'], 'reversed' => 1])
        // Undone once: a second click finds nothing.
        ->and(fn () => app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-08-01'), 'Again'))->toThrow(FieldError::class, 'fees.reissue.nothing');
});

it('refuses to approve a settlement asked for a leaving day that was changed since, and settles for the new day once it is rejected', function (): void {
    $fixture = alfSchool('annual');
    $pema = FeeEnrolments::enrol($fixture['section'], 'Pema');
    FeeCancellations::generateOn($pema, '2026-03-01', '2026-03-02 10:00:00');

    // Issued in March, settled in June: the cancellation waits for the principal.
    $fe = alfLeaving($fixture, $pema, '2026-07-14');
    expect(app(SettleLeaver::class)->handle($fe, 'Leaving the school'))->toBe(1);
    $request = FeeAdjustmentRequest::query()->where('status', AdjustmentRequestStatus::Submitted)->sole();
    expect($request->left_on?->toDateString())->toBe('2026-07-14')->and(alfMarks($pema))->toBe([]);

    alfLeaving($fixture, $pema, '2026-09-20');
    $approve = fn () => FeeCancellations::approve($fixture['school'], $request, $fixture['principal'], $fixture['accountant']);
    expect($approve)->toThrow(FieldError::class, 'fees.adjustment.stale')
        ->and(alfOwed($pema))->toBe(['Nu. 150,000.00', 'Nu. 150,000.00'])
        // While it waits the charge is the principal's, so the leaver is not offered again.
        ->and(alfListed($fe))->toBe([false, false]);

    FeeConcessions::decideAs($fixture['school'], $fixture['principal'], $fixture['accountant'], fn () => app(RejectAdjustmentRequest::class)->handle($request, 'The leaving day changed'));
    expect(alfListed($fe))->toBe([true, false])
        ->and(alfSettle($fixture, $fe))->toBe(1)
        ->and(alfMarks($pema))->toBe([['Nu. 62,500.00', '2026-10-01', '2026-09-20']])
        ->and(alfOwed($pema))->toBe(['Nu. 87,500.00', 'Nu. 87,500.00']);

    // The same request for the day that stands is approved as ever (the day has not come yet).
    $karma = FeeEnrolments::enrol($fixture['section'], 'Karma');
    FeeCancellations::generateOn($karma, '2026-03-01', '2026-03-02 10:00:00');
    $other = alfLeaving($fixture, $karma, '2026-07-14');
    expect(alfSettle($fixture, $other))->toBe(1)->and(alfOwed($karma))->toBe(['Nu. 62,500.00', 'Nu. 62,500.00']);
});

it('undoes a settlement for a day in advance when the student is made to leave today instead', function (): void {
    $fixture = alfSchool('annual');
    $pema = FeeEnrolments::enrol($fixture['section'], 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    $fe = alfLeaving($fixture, $pema, '2026-09-20');
    alfSettle($fixture, $fe);
    expect(alfMarks($pema))->toBe([['Nu. 62,500.00', '2026-10-01', '2026-09-20']]);

    // Leaves today after all: July to September are no longer kept either.
    alfLeaving($fixture, $pema, '2026-06-10');
    expect(alfStatus($pema))->toBe('left|left|')
        ->and(alfListed($fe))->toBe([true, false])
        ->and(alfSettle($fixture, $fe))->toBe(2)
        ->and(alfMarks($pema))->toBe([['Nu. 100,000.00', '2026-07-01', '2026-06-10']])
        ->and(alfOwed($pema))->toBe(['Nu. 50,000.00', 'Nu. 50,000.00'])
        ->and(alfListed($fe))->toBe([false, false]);
});

it('treats a pending leaver whose day has passed as the leaver they are, and re-issues from the month they come back', function (): void {
    $fixture = alfSchool('annual');
    $pema = FeeEnrolments::enrol($fixture['section'], 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    $fe = alfLeaving($fixture, $pema, '2026-07-14');
    alfSettle($fixture, $fe);

    // 15 July: the school is entered, and the student has left. The settlement stands as it is.
    Carbon::setTestNow('2026-07-15 10:00:00');
    ActsInSchool::signedIn($fixture['school'], $fixture['accountant']);
    expect(alfStatus($pema))->toBe('left|left|')
        ->and(Enrolment::query()->findOrFail($pema->id)->left_on?->toDateString())->toBe('2026-07-14')
        ->and(alfListed($fe))->toBe([false, false])
        ->and(alfSettle($fixture, $fe))->toBe(0)
        ->and(alfMarks($pema))->toBe([['Nu. 87,500.00', '2026-08-01', '2026-07-14']]);

    // Back on 5 October: August and September stay cancelled (the months away), October on is charged again.
    Carbon::setTestNow('2026-10-05 10:00:00');
    ActsInSchool::signedIn($fixture['school'], $fixture['admin']);
    app(ReadmitStudent::class)->handle(Student::query()->findOrFail($pema->student_id), $fixture['section'], CarbonImmutable::parse('2026-10-05'));
    ActsInSchool::signedIn($fixture['school'], $fixture['accountant']);
    $back = NeedsAttention::readmitted()[$fe->id];
    expect([$back['back']->toDateString(), $back['away']?->toDateString()])->toBe(['2026-10-01', '2026-08-01'])
        ->and(app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-10-01'), 'Back in October'))->toBe(1)
        ->and(alfOwed($pema))->toBe(['Nu. 125,000.00', 'Nu. 125,000.00']);
});

it('says what is still to be billed to a leaver whose day has not come, for the deposit release', function (): void {
    $fixture = alfSchool('monthly', LeaverChargedThrough::HalfYear);
    $pema = FeeEnrolments::enrol($fixture['section'], 'Pema');
    FeeDues::generate($pema, '2026-06-10');
    alfLeaving($fixture, $pema, '2026-06-20');

    // Charged through August: July and August are still to come.
    $still = LeaverCharges::stillToBill([$pema->student_id], CarbonImmutable::parse('2026-06-10'))[$pema->student_id] ?? null;
    expect($still === null ? null : [$still['through']->toDateString(), $still['amount']->format()])->toBe(['2026-08-31', 'Nu. 25,000.00']);

    // A student with no leaving day has nothing of the kind, and is not settled.
    $karma = FeeEnrolments::enrol($fixture['section'], 'Karma');
    expect(LeaverCharges::stillToBill([$karma->student_id], CarbonImmutable::parse('2026-06-10')))->toBe([])
        ->and(fn () => app(SettleLeaver::class)->handle(FeeEnrolments::ensure($karma), 'Leaving'))->toThrow(FieldError::class, 'fees.leaver.not_left')
        ->and(Student::query()->findOrFail($karma->student_id)->status)->toBe(StudentStatus::Active)
        ->and(Enrolment::query()->findOrFail($karma->id)->status)->toBe(EnrolmentStatus::Active);
});

it('leaves the settling to accounts: the office that records the day cannot settle or re-issue', function (): void {
    $fixture = alfSchool('annual');
    $pema = FeeEnrolments::enrol($fixture['section'], 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    $fe = alfLeaving($fixture, $pema, '2026-07-14');
    alfSettle($fixture, $fe);
    alfCancelLeaving($fixture, $pema);

    ActsInSchool::signedIn($fixture['school'], $fixture['admin']);
    expect(fn () => app(ReissueCancelledMonths::class)->handle($fe, CarbonImmutable::parse('2026-08-01'), 'Not leaving'))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SettleLeaver::class)->handle($fe, 'Leaving'))->toThrow(AuthorizationException::class);
    ActsInSchool::signedIn($fixture['school'], $fixture['accountant']);
    expect(alfMarks($pema))->toBe([['Nu. 87,500.00', '2026-08-01', '2026-07-14']]);
});

it('charges no month twice when a settlement for a changed day is followed by the real leaving and a return', function (bool $settledAgain): void {
    $fixture = alfSchool('annual');
    $pema = FeeEnrolments::enrol($fixture['section'], 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    // Settled for 14 July (August on cancelled), then the day is moved to 20 September.
    $fe = alfLeaving($fixture, $pema, '2026-07-14');
    alfSettle($fixture, $fe);
    alfLeaving($fixture, $pema, '2026-09-20');
    expect(alfMarks($pema))->toBe([['Nu. 87,500.00', '2026-08-01', '2026-07-14']]);
    if ($settledAgain) {
        alfSettle($fixture, $fe);
        expect(alfMarks($pema))->toBe([['Nu. 62,500.00', '2026-10-01', '2026-09-20']]);
    }

    // 21 September: the student has left, on 20 September. The settlement for 14 July, if it still stands, is for a
    // day they did not leave on: listed, and Settle puts it right.
    Carbon::setTestNow('2026-09-21 10:00:00');
    ActsInSchool::signedIn($fixture['school'], $fixture['accountant']);
    expect(alfStatus($pema))->toBe('left|left|')
        ->and(alfListed($fe))->toBe([! $settledAgain, false]);

    // Back on 5 November, before accounts did anything more.
    Carbon::setTestNow('2026-11-05 10:00:00');
    ActsInSchool::signedIn($fixture['school'], $fixture['admin']);
    app(ReadmitStudent::class)->handle(Student::query()->findOrFail($pema->student_id), $fixture['section'], CarbonImmutable::parse('2026-11-05'));
    ActsInSchool::signedIn($fixture['school'], $fixture['accountant']);

    // Accounts work the lists until they are empty, each offer once more than needed.
    $clicks = 0;
    for ($round = 0; $round < 6; $round++) {
        $back = NeedsAttention::readmitted()[$fe->id] ?? null;
        if ($back !== null) {
            app(ReissueCancelledMonths::class)->handle($fe, $back['back'], 'Back in November');
            $clicks++;
        }
        $gaps = NeedsAttention::away()[$fe->id] ?? [];
        if (array_filter($gaps, fn (array $gap): bool => ! $gap['reissue_first']) !== []) {
            app(SettleAwayMonths::class)->handle($fe, 'Away in October');
            $clicks++;
        }
        // What needs the principal (a month past its issue month) is approved.
        foreach (FeeAdjustmentRequest::query()->where('status', AdjustmentRequestStatus::Submitted)->orderBy('id')->get() as $request) {
            FeeCancellations::approve($fixture['school'], $request, $fixture['principal'], $fixture['accountant']);
        }
        // Whatever the order, the student never owes more than the year, and the books say the same.
        [$owed, $books] = alfOwed($pema);
        expect($owed)->toBe($books)
            ->and(Money::parse(str_replace(['Nu. ', ','], '', $owed))->compare(Money::parse('150000')) <= 0)->toBeTrue();
    }

    // The year less October, the one month away: Nu. 137,500. Nothing left on any list, and no click does more.
    expect($clicks)->toBeGreaterThan(0)
        ->and(alfOwed($pema))->toBe(['Nu. 137,500.00', 'Nu. 137,500.00'])
        ->and(alfListed($fe))->toBe([false, false])
        ->and(NeedsAttention::away())->toBe([])
        ->and(LeaverCharges::stale(Enrolment::query()->findOrFail($pema->id)))->toHaveCount(0);
})->with(['accounts settled again for the new day' => [true], 'accounts had not settled again' => [false]]);

it('holds no month close for a leaving day still to come, nor for one changed or cancelled that waits for accounts', function (): void {
    $fixture = alfSchool('annual');
    $pema = FeeEnrolments::enrol($fixture['section'], 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    /** @return array<string, bool> */
    $checks = function (): array {
        $passed = [];
        foreach (['2026-06-01', '2026-07-01', '2026-10-01'] as $month) {
            foreach (app(FeesCloseChecks::class)->forMonth(CarbonImmutable::parse($month)) as $check) {
                $passed[$month.' '.$check->name] = $check->passed;
            }
        }

        return $passed;
    };
    $before = $checks();
    expect($before['2026-06-01 '.FeesCloseChecks::AWAY_WAITING])->toBeTrue();

    // Recorded and not settled; settled; changed and waiting for accounts; cancelled and waiting for accounts: the
    // close checks read as they did before any of it (a leaver holds no close; only months away do).
    $fe = alfLeaving($fixture, $pema, '2026-07-14');
    expect($checks())->toBe($before);
    alfSettle($fixture, $fe);
    expect($checks())->toBe($before);
    alfLeaving($fixture, $pema, '2026-09-20');
    expect(alfListed($fe))->toBe([true, false])->and($checks())->toBe($before);
    alfCancelLeaving($fixture, $pema);
    expect(alfListed($fe))->toBe([false, true])->and($checks())->toBe($before);
});

it('keeps a student listed, and charges the cancelled months again once, when their enrolment is completed before accounts put a cancelled day right', function (): void {
    $fixture = alfSchool('annual');
    $pema = FeeEnrolments::enrol($fixture['section'], 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    // Settled for 14 July (August to February cancelled), then the office cancels the day: Nu. 62,500 owed.
    $fe = alfLeaving($fixture, $pema, '2026-07-14');
    alfSettle($fixture, $fe);
    alfCancelLeaving($fixture, $pema);
    expect(alfOwed($pema))->toBe(['Nu. 62,500.00', 'Nu. 62,500.00'])->and(alfListed($fe))->toBe([false, true]);

    // The year is finished before accounts act (what the promotion writes on the enrolment it completes).
    $ends = $fixture['year']->ends_on->toDateString();
    alfOffice($fixture, function () use ($pema, $ends): void {
        EnrolmentPlacement::query()->where('enrolment_id', $pema->id)->whereNull('ends_on')->firstOrFail()->fill(['ends_on' => $ends])->save();
        Enrolment::query()->findOrFail($pema->id)->fill(['status' => EnrolmentStatus::Completed, 'left_on' => $ends])->save();
    });

    // Still listed, with what to do; nothing else lists them, and the close is not held (as for any leaver).
    expect(alfListed($fe))->toBe([false, true])
        ->and(NeedsAttention::away())->toBe([])
        ->and(LeaverCharges::staleEnrolments())->toBe([$pema->id => true]);
    Livewire::test(Readmitted::class)->assertSee('Pema Dorji')->assertSee(__('fees.attention.day_cancelled'));
    $back = NeedsAttention::readmitted()[$fe->id];
    expect([$back['back']->toDateString(), $back['away']])->toBe(['2026-08-01', null])
        ->and(app(ReissueCancelledMonths::class)->handle($fe, $back['back'], 'Not leaving after all'))->toBe(1);

    // The whole year is charged, once; on no list; a second click finds a completed enrolment with nothing to undo.
    expect(alfOwed($pema))->toBe(['Nu. 150,000.00', 'Nu. 150,000.00'])
        ->and(alfMarks($pema))->toBe([])
        ->and(alfListed($fe))->toBe([false, false])
        ->and(LeaverCharges::staleEnrolments())->toBe([])
        ->and(fn () => app(ReissueCancelledMonths::class)->handle($fe, $back['back'], 'Again'))->toThrow(FieldError::class, 'fees.reissue.not_active')
        ->and(alfOwed($pema))->toBe(['Nu. 150,000.00', 'Nu. 150,000.00']);
});

it('gives a leaver whose day is still to come the same pay-in-time offer as one who has left', function (): void {
    $fixture = alfSchool('annual', rates: ['annual' => '0.05'], days: ['annual' => 30]);
    Carbon::setTestNow('2026-03-05 10:00:00');
    ActsInSchool::signedIn($fixture['school'], $fixture['accountant']);
    $gone = FeeEnrolments::enrol($fixture['section'], 'Pema');
    $going = FeeEnrolments::enrol($fixture['section'], 'Dawa');
    FeeDues::generate($gone, '2026-03-01');
    FeeDues::generate($going, '2026-03-01');
    /** What is owed, what money received on 20 March would settle (the offer), and what is written on the charge. */
    $state = fn (Enrolment $enrolment): array => [
        alfOwed($enrolment),
        (Outstanding::totals(Outstanding::openCharges([$enrolment->student_id]), CarbonImmutable::parse('2026-03-20'))[$enrolment->student_id] ?? Money::zero())->format(),
        FeeChargeAdjustment::query()->whereIn('fee_charge_id', FeeCharge::query()->where('enrolment_id', $enrolment->id)->select('id'))->orderBy('id')->get()
            ->map(fn (FeeChargeAdjustment $a): string => $a->kind->value.' '.$a->amount->format())->all(),
    ];

    // Both charged through March: one left yesterday, the other leaves on the 25th and still attends.
    $feGone = alfLeaving($fixture, $gone, '2026-03-04');
    $feGoing = alfLeaving($fixture, $going, '2026-03-25');
    expect(alfStatus($gone))->toBe('left|left|')->and(alfStatus($going))->toBe('active|active|2026-03-25')
        // Not yet settled: the same year's charge, the same offer on it.
        ->and($state($going))->toBe($state($gone))
        ->and($state($going)[0])->toBe(['Nu. 150,000.00', 'Nu. 150,000.00'])
        ->and($state($going)[1])->toBe('Nu. 142,500.00');

    // Settled: the same months go, and for both the cancellation ends the offer (R31): March is owed in full.
    alfSettle($fixture, $feGone);
    alfSettle($fixture, $feGoing);
    expect($state($going))->toBe($state($gone))
        ->and($state($going)[0])->toBe(['Nu. 12,500.00', 'Nu. 12,500.00'])
        ->and($state($going)[1])->toBe('Nu. 12,500.00');
    $offer = $state($going)[1];

    // Each pays on 20 March what is asked: the same result for both.
    Carbon::setTestNow('2026-03-20 10:00:00');
    ActsInSchool::signedIn($fixture['school'], $fixture['accountant']);
    foreach ([$gone, $going] as $n => $enrolment) {
        FeePayments::record([new PaymentLineInput($enrolment->student_id, Money::parse(str_replace(['Nu. ', ','], '', $offer)))], on: '2026-03-20', ref: 'MB-200'.$n);
    }
    expect($state($going))->toBe($state($gone))
        ->and($state($going)[0])->toBe(['Nu. 0.00', 'Nu. 0.00']);
});
