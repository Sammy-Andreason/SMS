<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\Input\RecordDepositInput;
use App\Modules\Fees\Actions\RecordDeposit;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Support\DepositNumbers;
use App\Modules\People\Models\Enrolment;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FeeRace;
use Tests\Support\LedgerChart;
use Tests\Support\RaceHolder;

/*
 * Security deposits at the same moment (pilot plan B2.2a; Review Focus 2), on two real connections (the second-process
 * pattern, as PaymentConcurrencyTest): two clerks saving one journal number as one student's deposit, the index the
 * real check; and a fee payment and a deposit of one student carrying one number, serialised by the student's fee
 * enrolments, the second refused without "the same transfer". The other side is a RaceHolder doing in SQL what the
 * other Action does.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** $enrolment's deposit as the form submits it: Nu. 12,500 by bank transfer into the bank on 12 March, number $ref. */
function drInput(Enrolment $enrolment, string $ref): RecordDepositInput
{
    return new RecordDepositInput((string) Str::uuid7(), $enrolment->student_id, Money::ngultrum(12_500), CarbonImmutable::parse('2026-03-12'), PaymentMethod::BankTransfer, LedgerChart::account('1100')->id, $ref);
}

/** The refusal $work answers with, or null. */
function drRefusal(Closure $work): ?FieldError
{
    try {
        $work();
    } catch (FieldError $e) {
        return $e;
    }

    return null;
}

it('lets one of two clerks saving one journal number as one student\'s deposit at the same moment win, and tells the other the first receipt', function (): void {
    FeeRace::run(function (FeeRace $r): void {
        $pema = $r->enrolment('Pema');
        // The other clerk saves BT-7001 as Pema's deposit and has not committed: this clerk's own check cannot see it.
        $other = ['school' => $r->school->id, 'deposit' => (string) Str::uuid7(), 'student' => $pema->student_id, 'account' => LedgerChart::account('1100')->id, 'user' => $r->user->id];
        $holder = RaceHolder::start('fees_two_deposit_clerks_holder', <<<'PHP'
            $pdo->prepare("insert into fee_deposits (id, school_id, student_id, kind, amount, received_on, entry_date, method, deposit_account_id, bank_ref, bank_ref_key, receipt_no, recorded_by_user_id, recorded_at, payload_hash, created_at, updated_at) values (?, ?, ?, 'received', 1250000, '2026-03-11', '2026-03-11', 'bank_transfer', ?, 'BT-7001', 'BT7001', 'DEP-2026-000901', ?, now(), 'other', now(), now())")
                ->execute([$c['deposit'], $c['school'], $c['student'], $c['account'], $c['user']]);
            echo 'saving';
            PHP, $other);

        $started = microtime(true);
        $refusal = drRefusal(fn () => app(RecordDeposit::class)->handle(drInput($pema, 'bt 7001')));
        $waited = microtime(true) - $started;

        // The index made it wait for the other insert, and refused it once that committed: the winner's receipt.
        expect($holder->output())->toBe('saving')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and([$refusal?->field, $refusal?->messageKey])->toBe(['bank_ref', 'fees.deposit.reference_used'])
            ->and($refusal?->replace)->toBe(['receipt' => 'DEP-2026-000901', 'date' => '11 Mar 2026', 'students' => 'Pema Dorji', 'amount' => 'Nu. 12,500.00', 'recorder' => 'Sonam Wangmo'])
            ->and(FeeDeposit::query()->pluck('id')->all())->toBe([$other['deposit']])
            ->and(DB::table('journals')->count())->toBe(0)
            ->and(DB::table('document_counters')->where('counter_key', DepositNumbers::COUNTER)->count())->toBe(0);
    }, ['Pema']);
});

it('serialises a fee payment and a deposit of one student carrying one journal number: the second is refused without the tick', function (): void {
    FeeRace::run(function (FeeRace $r): void {
        $pema = $r->enrolment('Pema');
        $vars = [
            'school' => $r->school->id, 'fee_enrolment' => FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole()->id, 'payment' => (string) Str::uuid7(), 'line' => (string) Str::uuid7(),
            'student' => $pema->student_id, 'account' => LedgerChart::account('1100')->id, 'user' => $r->user->id,
        ];
        // The other clerk records Pema's fees paid by BT-7001, as RecordPayment does: her fee enrolments first.
        $holder = RaceHolder::start('fees_payment_then_deposit_holder', <<<'PHP'
            $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
            $pdo->prepare("insert into fee_payments (id, school_id, receipt_no, received_on, entry_date, method, deposit_account_id, bank_ref, bank_ref_key, amount, recorded_by_user_id, recorded_at, payload_hash, created_at, updated_at) values (?, ?, 'RCT-2026-000901', '2026-03-12', '2026-03-12', 'bank_transfer', ?, 'BT-7001', 'BT7001', 1400000, ?, now(), 'other', now(), now())")
                ->execute([$c['payment'], $c['school'], $c['account'], $c['user']]);
            $pdo->prepare("insert into fee_payment_lines (id, school_id, fee_payment_id, student_id, amount, created_at, updated_at) values (?, ?, ?, ?, 1400000, now(), now())")
                ->execute([$c['line'], $c['school'], $c['payment'], $c['student']]);
            echo 'saving';
            PHP, $vars);

        $started = microtime(true);
        $refusal = drRefusal(fn () => app(RecordDeposit::class)->handle(drInput($pema, 'BT-7001')));
        $waited = microtime(true) - $started;

        // The deposit waited at Pema's fee enrolments, then saw the payment.
        expect($holder->output())->toBe('saving')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and([$refusal?->field, $refusal?->messageKey])->toBe(['bank_ref', 'fees.deposit.reference_on_receipt'])
            ->and($refusal?->replace['receipt'] ?? null)->toBe('RCT-2026-000901')
            ->and(FeeDeposit::query()->count())->toBe(0);

        // Ticked, it is recorded.
        $in = drInput($pema, 'BT-7001');
        $ticked = new RecordDepositInput($in->id, $in->studentId, $in->amount, $in->receivedOn, $in->method, $in->depositAccountId, $in->bankRef, sameTransfer: true);
        expect(app(RecordDeposit::class)->handle($ticked)->receipt_no)->toBe('DEP-2026-000001');
    }, ['Pema']);
});
