<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ApproveAdjustmentRequest;
use App\Modules\Fees\Actions\CancelCharge;
use App\Modules\Fees\Actions\GenerateDues;
use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\Input\RecordPaymentInput;
use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Queries\Outstanding;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FeeRace;
use Tests\Support\LedgerChart;
use Tests\Support\RaceHolder;

/*
 * Deciding a request at the same moment as other fee work (design 5.5), on two real connections: the other side is a
 * RaceHolder doing in SQL what the other Action does, in the same lock order. An approval locks the student's fee
 * enrolments before the request, so a payment that arrives between the request and the approval is either all in
 * or all out when the approval works its steps out; and two approvals of one request apply it once.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * FeeRace's school with Pema's March tuition charged in October, a request to cancel March, then Nu. 14,000 of hers
 * paid and held in advance; then $race with the principal acting.
 */
function arRace(Closure $race): void
{
    $principal = null;
    try {
        FeeRace::run(function (FeeRace $r) use ($race, &$principal): void {
            $principal = User::factory()->create(['display_name' => 'Karma Choden']);
            $pema = $r->enrolment('Pema');
            Carbon::setTestNow('2026-10-20 10:00:00');
            app(GenerateDues::class)->handle($pema->id, CarbonImmutable::parse('2026-03-01'));
            Carbon::setTestNow('2026-11-15 10:00:00');
            $march = FeeCharge::query()->sole();
            $request = app(CancelCharge::class)->handle($march, null, null, 'Charged in error');
            assert($request instanceof FeeAdjustmentRequest);
            // Paid after the request, all of it kept in advance (an empty split: the clerk put it on no charge).
            $payment = app(RecordPayment::class)->handle(new RecordPaymentInput((string) Str::uuid7(), CarbonImmutable::parse('2026-11-14'), PaymentMethod::Mbob, LedgerChart::account('1100')->id, 'MB-7001', null, null,
                [new PaymentLineInput($pema->student_id, Money::ngultrum(14_000), [])]));

            Auth::guard('web')->setUser($principal);
            app()->instance(AccessContext::class, new AccessContext($principal->id, [Role::Principal], null, [], null, app(PermissionRegistry::class)));
            $race($r, $march, $request, $payment);
        });
    } finally {
        // After FeeRace's purge of what it committed, which names the principal.
        $principal?->delete();
    }
}

it('an approval waits for a payment arriving after the request, then releases it too', function (): void {
    arRace(function (FeeRace $r, FeeCharge $march, FeeAdjustmentRequest $request, FeePayment $payment): void {
        $fe = FeeEnrolment::query()->sole();
        $line = $payment->lines()->sole();

        // Advance applied to March, as ApplyAdvance takes its locks: the student, the fee enrolment, the payment, then
        // the allocation (its journal is the Action's; this side only holds the rows).
        $holder = RaceHolder::start('fees_approve_against_payment_holder', <<<'PHP'
            $pdo->prepare('select id from students where id = ? for key share')->execute([$c['student']]);
            $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
            $pdo->prepare('select id from fee_payments where id = ? for update')->execute([$c['payment']]);
            $pdo->prepare("insert into fee_allocations (id, school_id, fee_payment_line_id, fee_charge_id, amount, allocated_on, at_receipt, by_user_id, created_at, updated_at) values (gen_random_uuid(), ?, ?, ?, 1400000, '2026-11-15', false, ?, now(), now())")
                ->execute([$c['school'], $c['line'], $c['charge'], $c['user']]);
            echo 'applied';
            PHP, ['school' => $r->school->id, 'student' => $march->student_id, 'fee_enrolment' => $fe->id, 'payment' => $payment->id, 'line' => $line->id, 'charge' => $march->id, 'user' => $r->user->id]);

        $started = microtime(true);
        app(ApproveAdjustmentRequest::class)->handle($request);
        $waited = microtime(true) - $started;

        // The approval waited at the fee enrolment, then saw the allocation and released it before cancelling.
        expect($holder->output())->toBe('applied')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and(FeeAllocation::query()->where('fee_charge_id', $march->id)->whereNotNull('releases_allocation_id')->where('allocated_on', '2026-11-15')->count())->toBe(1)
            ->and(Outstanding::of([$march])[$march->id]->format())->toBe('Nu. 0.00')
            ->and(Outstanding::allocationsInForce()->where('fee_allocations.fee_charge_id', $march->id)->count())->toBe(0)
            ->and(DB::table('fee_charge_adjustments')->where('kind', 'cancellation')->count())->toBe(1);
    });
});

it('an approval waits for another decision of the request, then applies nothing', function (): void {
    arRace(function (FeeRace $r, FeeCharge $march, FeeAdjustmentRequest $request): void {
        $fe = FeeEnrolment::query()->sole();

        // Another session decides it (a rejection) as the Actions do: the student, the fee enrolment, the request, the
        // decision. Two approvals meet the same locks; the second finds it decided either way (review M5: renamed).
        $holder = RaceHolder::start('fees_two_approvals_holder', <<<'PHP'
            $pdo->prepare('select id from students where id = ? for key share')->execute([$c['student']]);
            $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
            $pdo->prepare('select id from fee_adjustment_requests where id = ? for update')->execute([$c['request']]);
            $pdo->prepare("update fee_adjustment_requests set status = 'rejected', decision = 'rejected', decided_by_user_id = ?, decided_at = now(), decision_reason = 'No', updated_at = now() where id = ?")
                ->execute([$c['user'], $c['request']]);
            echo 'deciding';
            PHP, ['school' => $r->school->id, 'student' => $march->student_id, 'fee_enrolment' => $fe->id, 'request' => $request->id, 'user' => $r->user->id]);

        $started = microtime(true);
        $refused = refusedWith(fn () => app(ApproveAdjustmentRequest::class)->handle($request));
        $waited = microtime(true) - $started;

        // This approval waited for the other decision, then found the request decided under its lock: nothing applied.
        expect($holder->output())->toBe('deciding')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refused)->toBe('decision|fees.adjustment.not_submitted')
            ->and(DB::table('fee_charge_adjustments')->count())->toBe(0)
            ->and(DB::table('fee_allocations')->count())->toBe(0);
    });
});
