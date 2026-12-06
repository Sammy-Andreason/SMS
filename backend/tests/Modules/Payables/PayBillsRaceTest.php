<?php

declare(strict_types=1);

use App\Modules\Payables\Actions\VoidBillPayment;
use App\Modules\Payables\Models\BillPayment;
use App\Platform\Authorization\Role;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BillRace;
use Tests\Support\Bills;
use Tests\Support\LedgerChart;
use Tests\Support\RaceHolder;

/*
 * Two payments of one bill at the same moment (plan E3, Review Focus 1), on two real connections: the other side is a
 * RaceHolder paying the whole bill in SQL in PayBills' lock order (the supplier, then its bills in id order, then the
 * payment and its allocation). The second payment waits on the supplier, then reads what the first committed: the
 * bill owes nothing, so it is refused and nothing of it is written.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('two payments of the same bill at once never pay it twice', function (): void {
    BillRace::run(function (BillRace $r): void {
        $bill = Bills::submitted($r->supplier, 4_500, 'INV-1');

        // The other request pays the whole bill first, holding the supplier until it commits.
        $holder = RaceHolder::start('payables_two_payments_holder', <<<'PHP'
            $pdo->prepare('select id from suppliers where id = ? for update')->execute([$c['supplier']]);
            $pdo->prepare('select id from bills where id = ? for update')->execute([$c['bill']]);
            $pdo->prepare("insert into bill_payments (id, school_id, supplier_id, voucher_no, paid_on, entry_date, method, paid_from_account_id, reference, reference_key, amount, withheld_amount, recorded_by_user_id, recorded_at, payload_hash, created_at, updated_at)
                values (?, ?, ?, 'PV-RACE-1', '2026-11-15', '2026-11-15', 'bank_transfer', ?, 'FT-9', 'FT9', 450000, 0, ?, now(), 'race', now(), now())")
                ->execute([$c['payment'], $c['school'], $c['supplier'], $c['bank'], $c['user']]);
            $pdo->prepare('insert into bill_payment_allocations (id, school_id, bill_payment_id, bill_id, amount, created_at, updated_at) values (?, ?, ?, ?, 450000, now(), now())')
                ->execute([$c['allocation'], $c['school'], $c['payment'], $c['bill']]);
            echo 'paid';
            PHP, [
            'school' => $r->school->id, 'supplier' => $r->supplier->id, 'bill' => $bill->id, 'user' => $r->other->id,
            'payment' => (string) Str::uuid7(), 'allocation' => (string) Str::uuid7(), 'bank' => LedgerChart::account('1100')->id,
        ]);

        BillRace::actAs($r->accountant, Role::Accountant);
        $started = microtime(true);
        $refused = refusedWith(fn () => Bills::pay($r->supplier, [$bill->id => 4_500]));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('paid')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refused)->toBe('bills|payables.payment.over_owed')
            ->and(BillPayment::query()->pluck('voucher_no')->all())->toBe(['PV-RACE-1'])
            ->and(DB::table('bill_payment_allocations')->sum('amount'))->toEqual(450000)
            ->and(DB::table('journals')->where('source_type', 'payables.bill_payment')->count())->toBe(0);
    });
});

it('a supplier archived while a payment of theirs is being voided: the void waits on the supplier, then refuses (review m14)', function (): void {
    BillRace::run(function (BillRace $r): void {
        $bill = Bills::submitted($r->supplier, 4_500, 'INV-1');
        $payment = Bills::pay($r->supplier, [$bill->id => 4_500]);

        // The supplier is archived first (nothing is owed: the bill is paid), the row held until it commits.
        $holder = RaceHolder::start('payables_archive_void_holder', <<<'PHP'
            $pdo->prepare('select id from suppliers where id = ? for update')->execute([$c['supplier']]);
            $pdo->prepare('update suppliers set archived_at = now(), updated_at = now() where id = ?')->execute([$c['supplier']]);
            echo 'archived';
            PHP, ['school' => $r->school->id, 'supplier' => $r->supplier->id]);

        $started = microtime(true);
        $refused = refusedWith(fn () => app(VoidBillPayment::class)->handle($payment, 'Paid to the wrong supplier'));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('archived')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refused)->toBe('payment|payables.payment.void.supplier_archived')
            ->and(BillPayment::query()->whereKey($payment->id)->value('voided_at'))->toBeNull()
            ->and(DB::table('journals')->where('source_type', 'payables.bill_payment')->where('source_event', VoidBillPayment::EVENT)->count())->toBe(0);
    });
});
