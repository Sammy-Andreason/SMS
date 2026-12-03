<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\SetFeePlan;
use App\Modules\Fees\Actions\SettleLeaver;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\RefundStatus;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeCancellations;
use Tests\Support\FeeDues;
use Tests\Support\FeePayments;
use Tests\Support\FeeRefunds;

/*
 * A leaver's settlement (D22, design 4.3): charged up to and including the month of leaving; the unpaid later months
 * cancelled through CancelCharge, at once or for the principal; fees paid are not refunded.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** $enrolment's student leaves on $on (SaveStudent: the enrolment closes, status left). */
function slLeave(Enrolment $enrolment, string $on): FeeEnrolment
{
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => $on], Student::query()->findOrFail($enrolment->student_id));

    return FeeEnrolment::query()->where('enrolment_id', $enrolment->id)->sole();
}

it('settling a leaver cancels only the unpaid later months', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    // Half-yearly from March, set in October: both half-years charged then (Nu. 84,000 each).
    Carbon::setTestNow('2026-10-20 10:00:00');
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    Carbon::setTestNow('2026-11-15 10:00:00');
    [$first, $second] = FeeCharge::query()->orderBy('covers_from')->get()->all();
    // Nu. 35,000 paid: March, April, and half of May.
    FeePayments::record([[$pema->student_id, 35_000]]);

    $fe = slLeave($pema, '2026-04-10');
    // Issued last month: the principal decides each (design 6.3).
    expect(app(SettleLeaver::class)->handle($fe, 'Left on 10 April'))->toBe(2);

    $requests = FeeAdjustmentRequest::query()->orderBy('leaving_from')->get();
    expect($requests->map(fn (FeeAdjustmentRequest $r): array => [$r->fee_charge_id, $r->amount->format(), $r->months_from?->toDateString(), $r->leaving_from?->toDateString(), $r->status])->all())->toBe([
        // April is the leaving month; May is paid in part: its unpaid Nu. 7,000 goes with June to August, by amount
        // (design 4.3: the unpaid part is cancelled, D22; review I5). All of the second half-year goes, by month. Each
        // carries the settlement's mark: the first month it took (review I3).
        [$first->id, 'Nu. 49,000.00', null, '2026-05-01', AdjustmentRequestStatus::Submitted],
        [$second->id, 'Nu. 84,000.00', '2026-09-01', '2026-09-01', AdjustmentRequestStatus::Submitted],
    ]);
    $event = AuditEvent::query()->where('action', SettleLeaver::AUDIT)->sole();
    expect([$event->subject_id, $event->reason, $event->after])->toBe([$fe->id, 'Left on 10 April', ['left_on' => '2026-04-10', 'cancelled' => 0, 'requested' => 2]]);

    // While they wait, settling again asks nothing more.
    expect(app(SettleLeaver::class)->handle($fe, 'Left on 10 April'))->toBe(0);

    foreach ($requests as $request) {
        FeeCancellations::approve($school, $request, $principal, $accountant);
    }

    // Nothing paid was released (no refund of fees paid), nothing is owed for a month after leaving, nothing is in
    // advance, and each cancellation keeps the settlement's mark from its request.
    expect(FeeAllocation::query()->whereNotNull('releases_allocation_id')->count())->toBe(0)
        ->and(Outstanding::of([$first])[$first->id]->format())->toBe('Nu. 0.00')
        ->and(Outstanding::of([$second])[$second->id]->format())->toBe('Nu. 0.00')
        ->and(Outstanding::advancePerStudent())->toBe([])
        ->and(app(PartyBalances::class)->balance('fees.receivable', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 0.00')
        ->and(FeeChargeAdjustment::query()->where('kind', AdjustmentKind::Cancellation)->orderBy('leaving_from')->get()->map(fn (FeeChargeAdjustment $a): array => [$a->months_from?->toDateString(), $a->leaving_from?->toDateString()])->all())
        ->toBe([[null, '2026-05-01'], ['2026-09-01', '2026-09-01']]);

    // Settled: a second settlement finds nothing and writes nothing.
    expect(app(SettleLeaver::class)->handle($fe, 'Left on 10 April'))->toBe(0)
        ->and(AuditEvent::query()->where('action', SettleLeaver::AUDIT)->count())->toBe(1);
});

it('cancels unpaid later months at once, and neither applies nor releases advance a refund holds', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    // March and April charged as of April, and Nu. 200,000 paid: Nu. 172,000 in advance, all of it asked back.
    FeeDues::generate($pema, '2026-04-01');
    $payment = FeePayments::record([[$pema->student_id, 200_000]]);
    $refund = FeeRefunds::request($payment->lines()->sole(), 172_000, 'Paid the year by mistake');
    // May to November charged today, unpaid: the advance a refund holds is not used for them.
    FeeDues::generate($pema, '2026-11-01');
    expect(FeeCharge::query()->count())->toBe(9);

    $fe = slLeave($pema, '2026-04-30');
    // Issued this month and unpaid: each later month is cancelled at once.
    expect(app(SettleLeaver::class)->handle($fe, 'Left at the end of April'))->toBe(7)
        ->and(AuditEvent::query()->where('action', SettleLeaver::AUDIT)->sole()->after)->toBe(['left_on' => '2026-04-30', 'cancelled' => 7, 'requested' => 0])
        ->and(FeeAllocation::query()->count())->toBe(2)
        ->and($refund->refresh()->status)->toBe(RefundStatus::Submitted)
        ->and(Outstanding::advancePerStudent(RefundStatus::booked())[$pema->student_id]->format())->toBe('Nu. 172,000.00')
        ->and(app(PartyBalances::class)->balance('fees.advance', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 172,000.00')
        ->and(app(PartyBalances::class)->balance('fees.receivable', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 0.00')
        ->and(FeeRefund::query()->count())->toBe(1);
});

it('refuses a student who has not left, a blank reason, and anyone without fees.charge.adjust', function (): void {
    ['school' => $school, 'pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-11-01');
    $fe = FeeEnrolment::query()->sole();

    expect(refusedWith(fn () => app(SettleLeaver::class)->handle($fe, 'Left')))->toBe('enrolment|fees.leaver.not_left')
        ->and(refusedWith(fn () => app(SettleLeaver::class)->handle($fe, '  ')))->toBe('reason|fees.leaver.reason_required');

    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Facilitator));
    expect(fn () => app(SettleLeaver::class)->handle($fe, 'Left'))->toThrow(AuthorizationException::class);
});

it('refuses as stale an approval that would now release money paid after the settlement was asked for', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    // March to October charged in October: past their issue month, so each cancellation waits for the principal.
    Carbon::setTestNow('2026-10-20 10:00:00');
    FeeDues::generate($pema, '2026-10-01');
    Carbon::setTestNow('2026-11-15 10:00:00');
    $fe = slLeave($pema, '2026-04-30');
    app(SettleLeaver::class)->handle($fe, 'Left at the end of April');
    $may = FeeCancellations::chargeFor($pema, '2026-05-01');
    $request = FeeAdjustmentRequest::query()->where('fee_charge_id', $may->id)->sole();
    // Paid after the requests: every month, May too.
    FeePayments::record([[$pema->student_id, 112_000]]);

    // A leaver's months paid are not refunded (D22): approving now would release May's money to advance.
    expect(refusedWith(fn () => FeeCancellations::approve($school, $request, $principal, $accountant)))->toBe('decision|fees.adjustment.stale')
        ->and(FeeAllocation::query()->whereNotNull('releases_allocation_id')->count())->toBe(0);
});
