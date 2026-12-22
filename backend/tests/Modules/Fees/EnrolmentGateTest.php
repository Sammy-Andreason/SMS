<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\CancelCharge;
use App\Modules\Fees\Actions\RequestWriteOff;
use App\Modules\Fees\Actions\SetBillingPeriod;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\People\FeesEnrolmentChangeGate;
use App\Modules\Fees\PeriodKind;
use App\Modules\People\Actions\ChangeJoiningDay;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Actions\VoidEnrolment;
use App\Modules\People\Contracts\EnrolmentChangeGate;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeCancellations;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\FeeRace;
use Tests\Support\LockOrder;
use Tests\Support\Money\ChecksBooksAfterEach;
use Tests\Support\RaceHolder;

/*
 * Fees' EnrolmentChangeGate (design 4.3, O12): an enrolment is not voided while money hangs on it, a charge with an
 * amount in force (not all cancelled) or an allocation in force. The accountant cancels the charges first; a
 * payment's money is released to advance by the cancellation, which is the student's, not the enrolment's.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('binds Fees\' gate over People\'s default, whichever registers first', function (): void {
    expect(app(EnrolmentChangeGate::class))->toBeInstanceOf(FeesEnrolmentChangeGate::class);
});

it('voiding an enrolment with a payment is refused', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-03-01');
    FeePayments::record([[$pema->student_id, 14_000]]);

    expect(refusedWith(fn () => app(VoidEnrolment::class)->handle($pema)))->toBe('enrolment|fees.enrolment.has_money')
        ->and(Enrolment::query()->findOrFail($pema->id)->status)->toBe(EnrolmentStatus::Active);
});

it('voiding one with a charge unpaid is refused too', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-03-01');

    expect(refusedWith(fn () => app(VoidEnrolment::class)->handle($pema)))->toBe('enrolment|fees.enrolment.has_money');
});

it('voiding one with no money is allowed', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    // A fee enrolment, but nothing charged: nothing hangs on it.
    FeeEnrolments::ensure($pema);

    app(VoidEnrolment::class)->handle($pema);
    expect(Enrolment::query()->findOrFail($pema->id)->status)->toBe(EnrolmentStatus::Void);
});

it('voiding one whose charges are all cancelled is allowed', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    // March to November, each issued in November and unpaid: each cancelled at once.
    FeeDues::generate($pema, '2026-11-01');
    foreach (FeeCharge::query()->orderBy('covers_from')->get() as $charge) {
        app(CancelCharge::class)->handle($charge, null, null, 'Enrolled by mistake');
    }

    app(VoidEnrolment::class)->handle($pema);
    expect(Enrolment::query()->findOrFail($pema->id)->status)->toBe(EnrolmentStatus::Void);
});

it('a charge part cancelled still holds the enrolment, and so does one written off', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-11-01');
    $charges = FeeCharge::query()->orderBy('covers_from')->get();
    $november = $charges->pop() ?? throw new LogicException('no charges');
    foreach ($charges as $charge) {
        app(CancelCharge::class)->handle($charge, null, null, 'Enrolled by mistake');
    }
    app(CancelCharge::class)->handle($november, Money::ngultrum(4_000), null, 'Part in error');
    expect(refusedWith(fn () => app(VoidEnrolment::class)->handle($pema)))->toBe('enrolment|fees.enrolment.has_money');

    // Written off: the fee was charged and is bad debt, not a mistake (ruling): the enrolment stands.
    FeeCancellations::approve($school, app(RequestWriteOff::class)->handle($november, Money::ngultrum(10_000), 'Cannot be collected'), $principal, $accountant);
    // Its refusal says so: a charge written off cannot be cancelled, so cancelling first is no way out (review M4).
    expect(refusedWith(fn () => app(VoidEnrolment::class)->handle($pema)))->toBe('enrolment|fees.enrolment.written_off');
});

it('locks the enrolment, then its fee enrolment, before it writes', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    FeeEnrolments::ensure($pema);

    expect(LockOrder::record(fn () => app(VoidEnrolment::class)->handle($pema)))
        ->toBe(['enrolments update', 'fee_enrolments update', 'enrolment_placements update']);
});

it('a void waits for a payment holding the student\'s fee enrolments, and both finish', function (): void {
    FeeRace::run(function (FeeRace $r): void {
        $pema = $r->enrolment('Pema');
        $fe = FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole();

        // A payment for Pema, as RecordPayment takes its locks: the student FOR KEY SHARE, then her fee enrolments.
        $holder = RaceHolder::start('fees_void_against_payment_holder', <<<'PHP'
            $pdo->prepare('select id from students where id = ? for key share')->execute([$c['student']]);
            $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
            echo 'paying';
            PHP, ['school' => $r->school->id, 'student' => $pema->student_id, 'fee_enrolment' => $fe->id]);

        $started = microtime(true);
        app(VoidEnrolment::class)->handle($pema);
        $waited = microtime(true) - $started;

        // The void held the enrolment and waited at the fee enrolment (People's student-then-enrolment order kept:
        // the payment never asks for the enrolment), then found no money and voided it.
        expect($holder->output())->toBe('paying')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and(Enrolment::query()->findOrFail($pema->id)->status)->toBe(EnrolmentStatus::Void);
    });
});

it('a void waits for a charge being added to the enrolment, then is refused (review M5)', function (): void {
    FeeRace::run(function (FeeRace $r): void {
        $pema = $r->enrolment('Pema');
        $fe = FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole();

        // An ad hoc charge, as AddAdHocCharge takes its locks: the student, the enrolment FOR SHARE, the fee enrolment,
        // then the charge (its journal is the Action's; this side only holds and writes the row).
        $holder = RaceHolder::start('fees_void_against_charge_holder', <<<'PHP'
            $pdo->prepare('select id from students where id = ? for key share')->execute([$c['student']]);
            $pdo->prepare('select id from enrolments where id = ? for share')->execute([$c['enrolment']]);
            $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
            $pdo->prepare("insert into fee_charges (id, school_id, student_id, enrolment_id, fee_head_id, source, basis, amount, issued_on, due_on, description, created_at, updated_at) values (gen_random_uuid(), ?, ?, ?, ?, 'ad_hoc', 'ad_hoc', 500000, '2026-11-15', '2026-11-30', 'Trip', now(), now())")
                ->execute([$c['school'], $c['student'], $c['enrolment'], $c['head']]);
            echo 'charged';
            PHP, ['school' => $r->school->id, 'student' => $pema->student_id, 'enrolment' => $pema->id, 'fee_enrolment' => $fe->id, 'head' => $r->tuition->id]);

        $started = microtime(true);
        $refused = refusedWith(fn () => app(VoidEnrolment::class)->handle($pema));
        $waited = microtime(true) - $started;

        // The void waited at the enrolment, then saw the charge: refused, nothing written.
        expect($holder->output())->toBe('charged')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refused)->toBe('enrolment|fees.enrolment.has_money')
            ->and(Enrolment::query()->findOrFail($pema->id)->status)->toBe(EnrolmentStatus::Active);
    });
});

it('refuses a leave whose coming-year enrolment would be voided with fees on it, through Fees\' gate (review M5)', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    // A coming-year enrolment with a charge on it.
    $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15', 'status' => AcademicYearStatus::Upcoming]);
    $upcoming = Enrolment::factory()->create(['student_id' => $pema->student_id, 'academic_year_id' => $next->id, 'class_id' => $pema->class_id, 'joined_on' => '2027-03-01']);
    FeeEnrolment::factory()->create(['enrolment_id' => $upcoming->id, 'billing_from' => '2027-03-01', 'billing_to' => '2028-02-29']);
    FeeCharge::factory()->create(['enrolment_id' => $upcoming->id, 'student_id' => $pema->student_id]);
    ChecksBooksAfterEach::leaveUnchecked('the coming-year charge is a factory row with no journal: only the refusal is under test');

    expect(refusedWith(fn () => app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-11-15', 'upcoming_enrolment' => 'void'], Student::query()->findOrFail($pema->student_id))))
        ->toBe('enrolment|fees.enrolment.has_money')
        ->and(Enrolment::query()->findOrFail($pema->id)->status)->toBe(EnrolmentStatus::Active)
        ->and(Enrolment::query()->findOrFail($upcoming->id)->status)->toBe(EnrolmentStatus::Active);
});

it('lets the joining day move earlier, so the billing period can then start earlier (full test walk 2, Major 3)', function (): void {
    ['section' => $section] = FeeDues::school();
    // As the import leaves a student: joined on the day they were loaded.
    $pema = FeeEnrolments::enrol($section, 'Pema', '2026-11-14');
    $fe = FeeEnrolments::ensure($pema);
    $fullYear = fn (): ?string => refusedWith(fn () => app(SetBillingPeriod::class)->handle($pema, PeriodKind::FullYear, CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2027-02-01')));
    expect(FeeEnrolments::period($fe))->toBe(['2026-11-01', '2027-02-28', 'full_year'])
        ->and($fullYear())->toBe('from|fees.enrolment.before_earliest');

    app(ChangeJoiningDay::class)->handle($pema, CarbonImmutable::parse('2026-03-02'));

    // The billing period stays as it was until the accountant moves it, which is now accepted.
    expect(FeeEnrolments::period($fe))->toBe(['2026-11-01', '2027-02-28', 'full_year'])
        ->and($fullYear())->toBeNull()
        ->and(FeeEnrolments::period($fe))->toBe(['2026-03-01', '2027-02-28', 'full_year']);
});

it('refuses a joining day moved past the month fees are billed from, or past a month already charged', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    $move = fn (string $to): ?string => refusedWith(fn () => app(ChangeJoiningDay::class)->handle($pema, CarbonImmutable::parse($to)));

    // No fee enrolment yet: nothing of Fees' hangs on the day.
    expect($move('2026-04-10'))->toBeNull()->and($move('2026-03-01'))->toBeNull();

    // Billed from March: a day in March stays free; April would leave March billed before the student joined.
    $fe = FeeEnrolments::ensure($pema);
    expect(FeeEnrolments::period($fe)[0])->toBe('2026-03-01')
        ->and($move('2026-03-20'))->toBeNull()
        ->and($move('2026-04-01'))->toBe('joined_on|fees.enrolment.joining_after_billing')
        ->and(Enrolment::query()->findOrFail($pema->id)->joined_on->toDateString())->toBe('2026-03-20');

    // Charged for every month from March, then the billing period moved to start in May: the charges for March and
    // April still stand before it.
    FeeDues::generate($pema, '2026-11-01');
    app(SetBillingPeriod::class)->handle($pema, PeriodKind::Custom, CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2027-02-01'));
    expect($move('2026-05-02'))->toBe('joined_on|fees.enrolment.joining_after_charge')
        ->and($move('2026-04-02'))->toBe('joined_on|fees.enrolment.joining_after_charge');

    // With those two cancelled nothing is billed before May, and the day moves; June is still charged for May.
    foreach (FeeCharge::query()->where('enrolment_id', $pema->id)->whereDate('covers_from', '<', '2026-05-01')->get() as $charge) {
        app(CancelCharge::class)->handle($charge, null, null, 'Billed before the student joined');
    }
    expect($move('2026-05-02'))->toBeNull()
        ->and($move('2026-06-01'))->toBe('joined_on|fees.enrolment.joining_after_charge')
        ->and(Enrolment::query()->findOrFail($pema->id)->joined_on->toDateString())->toBe('2026-05-02');
});
