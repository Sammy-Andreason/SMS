<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\GenerateDues;
use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\Input\RecordPaymentInput;
use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\PaymentMethod;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FeeRace;
use Tests\Support\RaceHolder;

/*
 * Two generation runs for one enrolment at once (design 5.5: the job and the screen), on two real connections (the
 * second-process pattern). Both lock the student's fee enrolments FOR UPDATE before they read what exists, so the
 * second waits for the first and then finds its charge: a month is never charged twice. The exclusion constraint is
 * the backstop.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * Runs $race on FeeRace's committed school (tuition at Nu. 14,000 a month, published) with one enrolment
 * ($withFeeEnrolment: with its fee enrolment on the monthly plan). Cleans up after.
 *
 * @param  Closure(School, Enrolment, FeePlanInstalment, FeeHead): void  $race
 */
function generateRace(bool $withFeeEnrolment, Closure $race): void
{
    FeeRace::run(fn (FeeRace $r) => $race($r->school, $r->enrolment('Pema'), $r->march, $r->tuition), withFeeEnrolment: $withFeeEnrolment);
}

it('two runs at once add nothing twice', function (): void {
    generateRace(true, function (School $school, Enrolment $enrolment, FeePlanInstalment $march, FeeHead $tuition): void {
        $fe = FeeEnrolment::query()->where('enrolment_id', $enrolment->id)->sole();

        // The other run, as GenerateDues does: the fee enrolment FOR UPDATE, then March's charge, held open.
        $holder = RaceHolder::start('fees_generate_race_holder', <<<'PHP'
            $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
            $pdo->prepare("insert into fee_charges (id, school_id, student_id, enrolment_id, fee_head_id, source, basis, covers_from, covers_to, months, fee_plan_instalment_id, unit_amount, amount, issued_on, due_on, description, created_at, updated_at) values (?, ?, ?, ?, ?, 'schedule', 'plan', '2026-03-01', '2026-03-31', 1, ?, 1400000, 1400000, '2026-03-01', '2026-03-10', 'Tuition, March 2026', now(), now())")
                ->execute([$c['charge'], $c['school'], $c['student'], $c['enrolment'], $c['head'], $c['instalment']]);
            echo 'charging';
            PHP, ['school' => $school->id, 'fee_enrolment' => $fe->id, 'charge' => (string) Str::uuid7(), 'student' => $enrolment->student_id, 'enrolment' => $enrolment->id, 'head' => $tuition->id, 'instalment' => $march->id]);

        $started = microtime(true);
        $result = app(GenerateDues::class)->handle($enrolment->id, CarbonImmutable::parse('2026-03-01'));
        $waited = microtime(true) - $started;

        // It waited for the other run, then found March charged: nothing added, nothing posted.
        expect($holder->output())->toBe('charging')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($result->charges)->toBe(0)
            ->and(FeeCharge::query()->where('enrolment_id', $enrolment->id)->count())->toBe(1)
            ->and(DB::table('journals')->count())->toBe(0);
    });
});

it('a run that meets another making the fee enrolment waits for it, then charges under it', function (): void {
    generateRace(false, function (School $school, Enrolment $enrolment): void {
        // The other side makes this enrolment's fee enrolment as EnsureFeeEnrolment does: the creation lock, then
        // the row and its plan, held open.
        $holder = RaceHolder::start('fees_generate_ensure_race_holder', <<<'PHP'
            $pdo->prepare('select pg_advisory_xact_lock(hashtext(?))')->execute(['fee_enrolment:'.$c['enrolment']]);
            $pdo->prepare("insert into fee_enrolments (id, school_id, enrolment_id, billing_from, billing_to, period_kind, created_at, updated_at) values (?, ?, ?, '2026-03-01', '2027-02-28', 'full_year', now(), now())")
                ->execute([$c['fee_enrolment'], $c['school'], $c['enrolment']]);
            $pdo->prepare("insert into fee_enrolment_plans (id, school_id, fee_enrolment_id, plan, effective_from, created_at, updated_at) values (?, ?, ?, 'monthly', '2026-03-01', now(), now())")
                ->execute([$c['plan'], $c['school'], $c['fee_enrolment']]);
            echo 'enrolling';
            PHP, ['school' => $school->id, 'enrolment' => $enrolment->id, 'fee_enrolment' => $id = (string) Str::uuid7(), 'plan' => (string) Str::uuid7()]);

        $started = microtime(true);
        $result = app(GenerateDues::class)->handle($enrolment->id, CarbonImmutable::parse('2026-03-01'));
        $waited = microtime(true) - $started;

        // One fee enrolment, the other's, and March charged under it, once.
        expect($holder->output())->toBe('enrolling')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and(FeeEnrolment::query()->where('enrolment_id', $enrolment->id)->pluck('id')->all())->toBe([$id])
            ->and($result->charges)->toBe(1)
            ->and(FeeCharge::query()->where('enrolment_id', $enrolment->id)->count())->toBe(1);
    });
});

/**
 * The student's second fee enrolment, in the next year (2027), its row held FOR UPDATE by another process as every
 * money Action holds all of a student's fee enrolments (design 5.5 step 4). Returns the holder.
 */
function holdTheOtherFeeEnrolment(School $school, Enrolment $enrolment, string $name): RaceHolder
{
    $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
    $other = Enrolment::factory()->create(['student_id' => $enrolment->student_id, 'academic_year_id' => $next->id, 'class_id' => $enrolment->class_id, 'joined_on' => '2027-03-01']);
    $held = FeeEnrolment::factory()->create(['enrolment_id' => $other->id, 'billing_from' => '2027-03-01', 'billing_to' => '2028-02-29']);

    return RaceHolder::start($name, <<<'PHP'
        $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
        echo 'holding';
        PHP, ['school' => $school->id, 'fee_enrolment' => $held->id]);
}

it('a run for one enrolment waits while the student\'s other fee enrolment is held (two enrolments of one student)', function (): void {
    generateRace(true, function (School $school, Enrolment $enrolment): void {
        $holder = holdTheOtherFeeEnrolment($school, $enrolment, 'fees_generate_two_enrolments_holder');

        $started = microtime(true);
        $result = app(GenerateDues::class)->handle($enrolment->id, CarbonImmutable::parse('2026-03-01'));
        $waited = microtime(true) - $started;

        // Both of the student's fee enrolment rows are locked, not only this enrolment's: it waited, then charged.
        expect($holder->output())->toBe('holding')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($result->charges)->toBe(1);
    });
});

it('a payment waits while any of the student\'s fee enrolments is held', function (): void {
    generateRace(true, function (School $school, Enrolment $enrolment): void {
        $cash = DB::table('ledger_accounts')->where('code', '1010')->value('id');
        $holder = holdTheOtherFeeEnrolment($school, $enrolment, 'fees_payment_two_enrolments_holder');

        $started = microtime(true);
        $payment = app(RecordPayment::class)->handle(new RecordPaymentInput((string) Str::uuid7(), CarbonImmutable::parse('2026-03-12'), PaymentMethod::Cash, is_string($cash) ? $cash : null, null, null, null,
            [new PaymentLineInput($enrolment->student_id, Money::ngultrum(5_000))]));
        $waited = microtime(true) - $started;

        // It waited for the other side, then recorded: all of it advance (nothing was charged).
        expect($holder->output())->toBe('holding')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and(FeePayment::query()->whereKey($payment->id)->value('receipt_no'))->toBe('RCT-2026-000001');
    });
});
