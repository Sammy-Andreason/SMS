<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ApproveRefund;
use App\Modules\Fees\Actions\GenerateDues;
use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\Input\RecordPaymentInput;
use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\Actions\RequestRefund;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\RefundStatus;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FeeRace;
use Tests\Support\LedgerChart;
use Tests\Support\LockOrder;
use Tests\Support\RaceHolder;

/*
 * A refund at the same moment as other fee work on the same money (design 5.5, C10b), on two real connections: the
 * other side is a RaceHolder doing in SQL what the other Action does, in the same lock order (the student, the fee
 * enrolments, then the refund and the payment). Whichever is second waits, then sees what the first committed: a
 * refund never takes advance a charge has just taken, never comes from a payment just voided, and is decided once;
 * and, the other way round, advance applied or a void meanwhile finds the refund holding its part of the line.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * FeeRace's school with Pema's March tuition charged and Nu. 14,000 of hers paid and held in advance (an empty
 * split: the clerk put it on no charge); then $race.
 */
function rcRace(Closure $race): void
{
    FeeRace::run(function (FeeRace $r) use ($race): void {
        $pema = $r->enrolment('Pema');
        app(GenerateDues::class)->handle($pema->id, CarbonImmutable::parse('2026-03-01'));
        $payment = app(RecordPayment::class)->handle(new RecordPaymentInput((string) Str::uuid7(), CarbonImmutable::parse('2026-11-14'), PaymentMethod::Mbob, LedgerChart::account('1100')->id, 'MB-8001', null, null,
            [new PaymentLineInput($pema->student_id, Money::ngultrum(14_000), [])]));
        $race($r, FeeCharge::query()->sole(), $payment, $payment->lines()->sole());
    });
}

it('a refund asked while advance is applied to the same line waits, then finds nothing left', function (): void {
    rcRace(function (FeeRace $r, FeeCharge $march, FeePayment $payment, FeePaymentLine $line): void {
        // ApplyAdvance's locks (the student, the fee enrolment, the payment), then all of the line put on March.
        $holder = RaceHolder::start('fees_refund_against_advance_holder', <<<'PHP'
            $pdo->prepare('select id from students where id = ? for key share')->execute([$c['student']]);
            $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
            $pdo->prepare('select id from fee_payments where id = ? for update')->execute([$c['payment']]);
            $pdo->prepare("insert into fee_allocations (id, school_id, fee_payment_line_id, fee_charge_id, amount, allocated_on, at_receipt, by_user_id, created_at, updated_at) values (gen_random_uuid(), ?, ?, ?, 1400000, '2026-11-15', false, ?, now(), now())")
                ->execute([$c['school'], $c['line'], $c['charge'], $c['user']]);
            echo 'applied';
            PHP, ['school' => $r->school->id, 'student' => $line->student_id, 'fee_enrolment' => FeeEnrolment::query()->sole()->id, 'payment' => $payment->id, 'line' => $line->id, 'charge' => $march->id, 'user' => $r->user->id]);

        // Review M6: the refusal is the Action's own, read under its locks, not the trigger's answer to an insert.
        $inserts = 0;
        DB::listen(function (QueryExecuted $query) use (&$inserts): void {
            $inserts += str_starts_with($query->sql, 'insert into "fee_refunds"') ? 1 : 0;
        });
        $refused = null;
        $started = microtime(true);
        $locks = LockOrder::record(function () use ($line, &$refused): void {
            $refused = refusedWith(fn () => app(RequestRefund::class)->handle($line, Money::ngultrum(6_000), 'Paid twice'));
        });
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('applied')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refused)->toBe('amount|fees.refund.more_than_advance')
            ->and($locks)->toBe(['students key share', 'fee_enrolments update', 'fee_payments update'])
            ->and($inserts)->toBe(0)
            ->and(FeeRefund::query()->count())->toBe(0);
    });
});

it('advance applied while a refund is asked of the same line waits, then finds the refund holding it', function (): void {
    rcRace(function (FeeRace $r, FeeCharge $march, FeePayment $payment, FeePaymentLine $line): void {
        // The other order: the refund asked first, in a transaction still open while ApplyAdvance's locks wait.
        DB::beginTransaction();
        app(RequestRefund::class)->handle($line, Money::ngultrum(6_000), 'Paid twice');
        $holder = RaceHolder::startBlocked('fees_advance_against_refund_holder', <<<'PHP'
            $pdo->prepare('select id from students where id = ? for key share')->execute([$c['student']]);
            $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
            $pdo->prepare('select id from fee_payments where id = ? for update')->execute([$c['payment']]);
            $pdo->exec('savepoint apply');
            try {
                $pdo->prepare("insert into fee_allocations (id, school_id, fee_payment_line_id, fee_charge_id, amount, allocated_on, at_receipt, by_user_id, created_at, updated_at) values (gen_random_uuid(), ?, ?, ?, 1400000, '2026-11-15', false, ?, now(), now())")
                    ->execute([$c['school'], $c['line'], $c['charge'], $c['user']]);
                echo 'applied';
            } catch (PDOException $e) {
                $pdo->exec('rollback to savepoint apply');
                echo trim((string) strtok(substr($e->getMessage(), strpos($e->getMessage(), 'ERROR:') + 6), ':'));
            }
            PHP, ['school' => $r->school->id, 'student' => $line->student_id, 'fee_enrolment' => FeeEnrolment::query()->sole()->id, 'payment' => $payment->id, 'line' => $line->id, 'charge' => $march->id, 'user' => $r->user->id]);
        DB::commit();

        // It waited for the refund's commit, then the line held Nu. 6,000 for it: all 14,000 could not go on March.
        expect($holder->output())->toBe('fee_allocations_within_line')
            ->and(FeeRefund::query()->sole()->status)->toBe(RefundStatus::Submitted)
            ->and(DB::table('fee_allocations')->where('at_receipt', false)->count())->toBe(0);
    });
});

it('a payment voided while a refund is asked of its line waits, then is refused', function (): void {
    rcRace(function (FeeRace $r, FeeCharge $march, FeePayment $payment, FeePaymentLine $line): void {
        DB::beginTransaction();
        app(RequestRefund::class)->handle($line, Money::ngultrum(6_000), 'Paid twice');
        $holder = RaceHolder::startBlocked('fees_void_against_refund_holder', <<<'PHP'
            $pdo->prepare('select id from students where id = ? for key share')->execute([$c['student']]);
            $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
            $pdo->prepare('select id from fee_payments where id = ? for update')->execute([$c['payment']]);
            $pdo->exec('savepoint void');
            try {
                $pdo->prepare("update fee_payments set voided_at = now(), voided_by_user_id = ?, void_reason = 'The transfer was reversed', updated_at = now() where id = ?")
                    ->execute([$c['user'], $c['payment']]);
                echo 'voided';
            } catch (PDOException $e) {
                $pdo->exec('rollback to savepoint void');
                echo trim((string) strtok(substr($e->getMessage(), strpos($e->getMessage(), 'ERROR:') + 6), ':'));
            }
            PHP, ['school' => $r->school->id, 'student' => $line->student_id, 'fee_enrolment' => FeeEnrolment::query()->sole()->id, 'payment' => $payment->id, 'user' => $r->user->id]);
        DB::commit();

        // VoidPayment would have refused it under the same locks; the backstop holds the raw update too.
        expect($holder->output())->toBe('fee_payments_void_without_refunds')
            ->and($payment->refresh()->voided_at)->toBeNull();
    });
});

it('a refund asked while its payment is voided waits, then is refused', function (): void {
    rcRace(function (FeeRace $r, FeeCharge $march, FeePayment $payment, FeePaymentLine $line): void {
        // VoidPayment's locks (the student, the fee enrolment, the payment), then its void columns.
        $holder = RaceHolder::start('fees_refund_against_void_holder', <<<'PHP'
            $pdo->prepare('select id from students where id = ? for key share')->execute([$c['student']]);
            $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
            $pdo->prepare('select id from fee_payments where id = ? for update')->execute([$c['payment']]);
            $pdo->prepare("update fee_payments set voided_at = now(), voided_by_user_id = ?, void_reason = 'The transfer was reversed', updated_at = now() where id = ?")
                ->execute([$c['user'], $c['payment']]);
            echo 'voided';
            PHP, ['school' => $r->school->id, 'student' => $line->student_id, 'fee_enrolment' => FeeEnrolment::query()->sole()->id, 'payment' => $payment->id, 'user' => $r->user->id]);

        $started = microtime(true);
        $refused = refusedWith(fn () => app(RequestRefund::class)->handle($line, Money::ngultrum(6_000), 'Paid twice'));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('voided')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refused)->toBe('line|fees.refund.payment_voided')
            ->and(FeeRefund::query()->count())->toBe(0);
    });
});

it('a refund approved twice at once is decided once', function (): void {
    $principal = null;
    try {
        rcRace(function (FeeRace $r, FeeCharge $march, FeePayment $payment, FeePaymentLine $line) use (&$principal): void {
            $refund = app(RequestRefund::class)->handle($line, Money::ngultrum(6_000), 'Paid twice');
            $principal = User::factory()->create(['display_name' => 'Karma Choden']);
            Auth::guard('web')->setUser($principal);
            app()->instance(AccessContext::class, new AccessContext($principal->id, [Role::Principal], null, [], null, app(PermissionRegistry::class)));

            // Another approver first, as ApproveRefund does: the student, the fee enrolment, the refund, the payment,
            // then the decision.
            $holder = RaceHolder::start('fees_two_refund_approvals_holder', <<<'PHP'
                $pdo->prepare('select id from students where id = ? for key share')->execute([$c['student']]);
                $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
                $pdo->prepare('select id from fee_refunds where id = ? for update')->execute([$c['refund']]);
                $pdo->prepare('select id from fee_payments where id = ? for update')->execute([$c['payment']]);
                $pdo->prepare("update fee_refunds set status = 'approved', decision = 'approved', decided_by_user_id = ?, decided_at = now(), updated_at = now() where id = ?")
                    ->execute([$c['user'], $c['refund']]);
                echo 'approved';
                PHP, ['school' => $r->school->id, 'student' => $line->student_id, 'fee_enrolment' => FeeEnrolment::query()->sole()->id, 'refund' => $refund->id, 'payment' => $payment->id, 'user' => $r->user->id]);

            $started = microtime(true);
            $refused = refusedWith(fn () => app(ApproveRefund::class)->handle($refund));
            $waited = microtime(true) - $started;

            expect($holder->output())->toBe('approved')
                ->and($waited)->toBeGreaterThan(0.5)
                ->and($refused)->toBe('decision|fees.refund.not_submitted')
                ->and(FeeRefund::query()->sole()->only(['status', 'decided_by_user_id']))->toEqual(['status' => RefundStatus::Approved, 'decided_by_user_id' => $r->user->id])
                ->and(DB::table('journals')->where('source_type', 'fees.refund')->count())->toBe(0);
        });
    } finally {
        // After FeeRace's purge of what it committed, which names the principal.
        $principal?->delete();
    }
});
