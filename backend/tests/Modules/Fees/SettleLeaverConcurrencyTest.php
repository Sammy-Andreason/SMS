<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\CancelCharge;
use App\Modules\Fees\Actions\GenerateDues;
use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\Input\RecordPaymentInput;
use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\Actions\SettleLeaver;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\PaymentMethod;
use App\Modules\People\EnrolmentStatus;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\FeeRace;
use Tests\Support\LedgerChart;
use Tests\Support\RaceHolder;

/*
 * A leaver's settlement at the same moment as other fee work (review I2), on two real connections: the settlement is
 * worked out under CancelCharge's own locks, so what it cancels is decided on the charges as they are when it holds
 * them. The other side is a RaceHolder doing in SQL what the other Action does, in the module's lock order.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * FeeRace's school with Pema's March and April charged today (issued today: an unpaid one is cancelled at once), then
 * Pema left on 20 March; then $race with April's charge.
 */
function scRace(Closure $race): void
{
    FeeRace::run(function (FeeRace $r) use ($race): void {
        $pema = $r->enrolment('Pema');
        app(GenerateDues::class)->handle($pema->id, CarbonImmutable::parse('2026-11-15'));
        $pema->forceFill(['status' => EnrolmentStatus::Left, 'left_on' => '2026-03-20'])->save();
        $april = FeeCharge::query()->where('covers_from', '2026-04-01')->sole();
        $race($r, $april, FeeEnrolment::query()->sole());
    });
}

it('a payment landing first keeps April paid: the settlement cancels nothing of it and asks nothing', function (): void {
    scRace(function (FeeRace $r, FeeCharge $april, FeeEnrolment $fe): void {
        // Nu. 14,000 paid and kept in advance (an empty split), then applied to April by another session as
        // ApplyAdvance takes its locks: the student, the fee enrolment, the payment, then the allocation.
        $payment = app(RecordPayment::class)->handle(new RecordPaymentInput((string) Str::uuid7(), CarbonImmutable::parse('2026-11-14'), PaymentMethod::Mbob, LedgerChart::account('1100')->id, 'MB-7101', null, null,
            [new PaymentLineInput($april->student_id, Money::ngultrum(14_000), [])]));
        $holder = RaceHolder::start('fees_settle_against_payment_holder', <<<'PHP'
            $pdo->prepare('select id from students where id = ? for key share')->execute([$c['student']]);
            $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
            $pdo->prepare('select id from fee_payments where id = ? for update')->execute([$c['payment']]);
            $pdo->prepare("insert into fee_allocations (id, school_id, fee_payment_line_id, fee_charge_id, amount, allocated_on, at_receipt, by_user_id, created_at, updated_at) values (gen_random_uuid(), ?, ?, ?, 1400000, '2026-11-15', false, ?, now(), now())")
                ->execute([$c['school'], $c['line'], $c['charge'], $c['user']]);
            echo 'paid';
            PHP, ['school' => $r->school->id, 'student' => $april->student_id, 'fee_enrolment' => $fe->id, 'payment' => $payment->id, 'line' => $payment->lines()->sole()->id, 'charge' => $april->id, 'user' => $r->user->id]);

        $started = microtime(true);
        $settled = app(SettleLeaver::class)->handle($fe, 'Left on 20 March');
        $waited = microtime(true) - $started;

        // The settlement waited, then found April paid: nothing to cancel, no request to cancel a paid month, nothing
        // released (D22).
        expect($holder->output())->toBe('paid')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($settled)->toBe(0)
            ->and(FeeAdjustmentRequest::query()->count())->toBe(0)
            ->and(FeeChargeAdjustment::query()->where('fee_charge_id', $april->id)->count())->toBe(0)
            ->and(FeeAllocation::query()->whereNotNull('releases_allocation_id')->count())->toBe(0);
    });
});

it('two settlements at once cancel once: the second, under the locks, finds nothing more', function (): void {
    scRace(function (FeeRace $r, FeeCharge $april, FeeEnrolment $fe): void {
        // Nu. 4,000 of April cancelled by hand first: the settlement takes the rest by amount.
        app(CancelCharge::class)->handle($april, Money::ngultrum(4_000), null, 'Overcharged');

        // The other settlement, as CancelCharge takes its locks: the student, the fee enrolment, then its cancellation.
        $holder = RaceHolder::start('fees_two_settlements_holder', <<<'PHP'
            $pdo->prepare('select id from students where id = ? for key share')->execute([$c['student']]);
            $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
            $pdo->prepare("insert into fee_charge_adjustments (id, school_id, fee_charge_id, kind, amount, effective_on, reason, by_user_id, leaving_from, created_at, updated_at) values (gen_random_uuid(), ?, ?, 'cancellation', 1000000, '2026-11-15', 'Left on 20 March', ?, '2026-04-01', now(), now())")
                ->execute([$c['school'], $c['charge'], $c['user']]);
            echo 'settled';
            PHP, ['school' => $r->school->id, 'student' => $april->student_id, 'fee_enrolment' => $fe->id, 'charge' => $april->id, 'user' => $r->user->id]);

        $settled = app(SettleLeaver::class)->handle($fe, 'Left on 20 March');

        expect($holder->output())->toBe('settled')
            ->and($settled)->toBe(0)
            ->and(FeeChargeAdjustment::query()->where('fee_charge_id', $april->id)->where('kind', AdjustmentKind::Cancellation)->count())->toBe(2);
    });
});
