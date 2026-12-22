<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\SettleLeaver;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\LeaverChargedThrough;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeCancellations;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;

/*
 * Fees already paid are not given back when a student leaves (the pilot accountant's answer of 21 December 2026:
 * "once school fees are paid no refund is allowed, only the security deposit"), under the rule that a leaver pays up
 * to the month they leave in. This is how a leaver's settlement has always worked for every school (D22: only the
 * unpaid part of later months is cancelled, nothing paid moves), so there is no setting; these tests pin it at the
 * pilot's prices: tuition Nu. 12,500 a month, Nu. 37,500 a quarter, Nu. 1,50,000 a year, 5% off the year when paid in
 * time. The books are verified after each test (tests/Pest.php).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * FeeDues' school at the pilot's prices with $plan the default plan and the annual plan 5% off when paid within 30
 * days, a principal, the accountant signed in; the leaver rule left as a new school has it.
 *
 * @return array{school: School, section: Section, approve: Closure(): void}
 */
function lpkSchool(string $plan): array
{
    $fixture = FeeDues::school(publish: false);
    $draft = FeeScheduleVersion::query()->where('academic_year_id', $fixture['year']->id)->with('terms')->sole();
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'), [['head_id' => FeeDues::head('TUI')->id, 'class_id' => null, 'amount' => Money::ngultrum(12_500)]],
        [...$draft->rates(), 'annual' => '0.05'], ['annual' => 30]);
    app(SaveSetting::class)->handle('fees.default_plan', $plan);
    $principal = FeeConcessions::userWith($fixture['school'], Role::Principal);
    ActsInSchool::signedIn($fixture['school'], $fixture['accountant']);

    return ['school' => $fixture['school'], 'section' => $fixture['section'], 'approve' => function () use ($fixture, $principal): void {
        foreach (FeeAdjustmentRequest::query()->where('status', AdjustmentRequestStatus::Submitted)->orderBy('id')->get() as $request) {
            FeeCancellations::approve($fixture['school'], $request, $principal, $fixture['accountant']);
        }
    }];
}

/** $enrolment's student leaves on $on and is settled; how many charges the settlement cancelled or asked to cancel. */
function lpkLeaveAndSettle(Enrolment $enrolment, string $on): int
{
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => $on], Student::query()->findOrFail($enrolment->student_id));

    return app(SettleLeaver::class)->handle(FeeEnrolment::query()->where('enrolment_id', $enrolment->id)->sole(), 'Left the school');
}

/**
 * What the leaving left behind: [cancelled in force, plan discount in force, still owed, held in advance, refunds].
 *
 * @return array{string, string, string, string, int}
 */
function lpkAfter(Enrolment $enrolment): array
{
    $inForce = fn (AdjustmentKind $kind): Money => Money::sum(FeeChargeAdjustment::query()->where('kind', $kind)->whereNull('reverses_adjustment_id')
        ->whereIn('fee_charge_id', FeeCharge::query()->where('enrolment_id', $enrolment->id)->select('id'))
        ->whereNotIn('id', FeeChargeAdjustment::query()->whereNotNull('reverses_adjustment_id')->select('reverses_adjustment_id'))->get()
        ->map(fn (FeeChargeAdjustment $a): Money => $a->amount)->all());

    return [
        $inForce(AdjustmentKind::Cancellation)->format(),
        $inForce(AdjustmentKind::PlanDiscount)->format(),
        (Outstanding::perStudent()[$enrolment->student_id] ?? Money::zero())->format(),
        (Outstanding::advancePerStudent()[$enrolment->student_id] ?? Money::zero())->format(),
        FeeRefund::query()->count(),
    ];
}

it('charges a leaver through the month they leave in at a school that has set nothing', function (): void {
    lpkSchool('annual');

    expect(app(Settings::class)->string(LeaverChargedThrough::SETTING))->toBe('month');
});

it('gives nothing back to a family that paid the year in March less the 5% and left in April: no cancellation, no credit, no refund, and the discount stays', function (): void {
    ['section' => $section] = lpkSchool('annual');
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(142_500))], on: '2026-03-20');

    expect(lpkLeaveAndSettle($pema, '2026-04-14'))->toBe(0)
        ->and(FeeAdjustmentRequest::query()->count())->toBe(0)
        ->and(lpkAfter($pema))->toBe(['Nu. 0.00', 'Nu. 7,500.00', 'Nu. 0.00', 'Nu. 0.00', 0]);
});

it('gives nothing back to a family that paid the year in full after March and left in April', function (): void {
    ['section' => $section] = lpkSchool('annual');
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(150_000))], on: '2026-04-02');

    expect(lpkLeaveAndSettle($pema, '2026-04-14'))->toBe(0)
        ->and(lpkAfter($pema))->toBe(['Nu. 0.00', 'Nu. 0.00', 'Nu. 0.00', 'Nu. 0.00', 0]);
});

it('keeps a quarter paid in full when the student leaves in its second month', function (): void {
    ['section' => $section] = lpkSchool('quarterly');
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(37_500))], on: '2026-03-05');

    expect(lpkLeaveAndSettle($pema, '2026-04-14'))->toBe(0)
        ->and(lpkAfter($pema))->toBe(['Nu. 0.00', 'Nu. 0.00', 'Nu. 0.00', 'Nu. 0.00', 0]);
});

it('cancels only what is unpaid of the months after leaving: a quarter paid in part keeps every ngultrum paid and leaves no credit', function (): void {
    ['section' => $section, 'approve' => $approve] = lpkSchool('quarterly');
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    // March and April, Nu. 25,000, and Nu. 5,000 of May.
    FeePayments::record([new PaymentLineInput($pema->student_id, Money::ngultrum(30_000))], on: '2026-03-05');

    expect(lpkLeaveAndSettle($pema, '2026-04-14'))->toBe(1);
    $approve();

    // Of May's Nu. 12,500 the unpaid Nu. 7,500 is cancelled; the Nu. 5,000 paid towards it stays the school's.
    expect(lpkAfter($pema))->toBe(['Nu. 7,500.00', 'Nu. 0.00', 'Nu. 0.00', 'Nu. 0.00', 0]);
});
