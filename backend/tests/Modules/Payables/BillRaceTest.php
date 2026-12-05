<?php

declare(strict_types=1);

use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Payables\Actions\ApproveBill;
use App\Modules\Payables\Actions\SubmitBill;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Platform\Authorization\Role;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BillRace;
use Tests\Support\Bills;
use Tests\Support\RaceHolder;

/*
 * Bills at the same moment as other work on them (plan E2a lock order), on two real connections: the other side is a
 * RaceHolder doing in SQL what the other request does, in the same lock order (the school's setting writes, the
 * supplier, the bill, the month). Whichever is second waits, then sees what the first committed.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('approving twice at once approves once', function (): void {
    BillRace::run(function (BillRace $r): void {
        $bill = Bills::submitted($r->supplier, 40_000);
        expect($bill->status)->toBe(BillStatus::Submitted);

        // Another principal approves it first, as ApproveBill does: the supplier, then the bill, then the decision.
        $holder = RaceHolder::start('payables_two_bill_approvals_holder', <<<'PHP'
            $pdo->prepare('select id from suppliers where id = ? for update')->execute([$c['supplier']]);
            $pdo->prepare('select id from bills where id = ? for update')->execute([$c['bill']]);
            $pdo->prepare("update bills set status = 'approved', decision = 'approved', decided_by_user_id = ?, decided_at = now(), entry_date = bill_date, updated_at = now() where id = ?")
                ->execute([$c['user'], $c['bill']]);
            echo 'approved';
            PHP, ['school' => $r->school->id, 'supplier' => $bill->supplier_id, 'bill' => $bill->id, 'user' => $r->other->id]);

        BillRace::actAs($r->principal, Role::Principal);
        $started = microtime(true);
        $refused = refusedWith(fn () => app(ApproveBill::class)->handle($bill));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('approved')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refused)->toBe('decision|payables.bill.not_submitted')
            ->and(Bill::query()->sole()->only(['status', 'decided_by_user_id']))->toEqual(['status' => BillStatus::Approved, 'decided_by_user_id' => $r->other->id])
            ->and(DB::table('journals')->where('source_type', 'payables.bill')->count())->toBe(0);
    });
});

it('submitting twice at once submits once', function (): void {
    BillRace::run(function (BillRace $r): void {
        $bill = Bills::draft($r->supplier, [Bills::line('5120', 40_000)]);

        // Another click submits it first, as SubmitBill does: the setting writes, the supplier, the bill, the status.
        $holder = RaceHolder::start('payables_two_bill_submits_holder', <<<'PHP'
            $pdo->prepare('select pg_advisory_xact_lock(hashtext(?))')->execute(['school_settings:'.$c['school']]);
            $pdo->prepare('select id from suppliers where id = ? for update')->execute([$c['supplier']]);
            $pdo->prepare('select id from bills where id = ? for update')->execute([$c['bill']]);
            $pdo->prepare("update bills set status = 'submitted', submitted_by_user_id = ?, submitted_at = now(), updated_at = now() where id = ?")
                ->execute([$c['user'], $c['bill']]);
            echo 'submitted';
            PHP, ['school' => $r->school->id, 'supplier' => $bill->supplier_id, 'bill' => $bill->id, 'user' => $r->accountant->id]);

        $started = microtime(true);
        $refused = refusedWith(fn () => app(SubmitBill::class)->handle($bill));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('submitted')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refused)->toBe('form|payables.bill.not_a_draft')
            ->and(Bill::query()->sole()->status)->toBe(BillStatus::Submitted);
    });
});

it('a submit while the limit is saved waits, then reads the new limit', function (): void {
    BillRace::run(function (BillRace $r): void {
        // Nu. 8,000: at or below the default limit of Nu. 10,000, above the Nu. 5,000 being saved.
        $bill = Bills::draft($r->supplier, [Bills::line('5120', 8_000)]);

        // The principal saves a lower limit first, as SaveSetting does: the setting writes' lock, then the row.
        $holder = RaceHolder::start('payables_limit_saved_holder', <<<'PHP'
            $pdo->prepare('select pg_advisory_xact_lock(hashtext(?))')->execute(['school_settings:'.$c['school']]);
            $pdo->prepare("insert into school_settings (id, school_id, key, value, created_at, updated_at) values (?, ?, 'payables.bill.approval_limit', '500000', now(), now())")
                ->execute([$c['id'], $c['school']]);
            echo 'saved';
            PHP, ['school' => $r->school->id, 'id' => (string) Str::uuid7()]);

        $started = microtime(true);
        $submitted = app(SubmitBill::class)->handle($bill);
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('saved')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($submitted->status)->toBe(BillStatus::Submitted);
    });
});

it('an approval while its month is closed waits, then posts on today', function (): void {
    Carbon::setTestNow('2026-12-15 10:00:00');
    BillRace::run(function (BillRace $r): void {
        $bill = Bills::submitted($r->supplier, 40_000, billDate: '2026-11-20');
        $november = FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole()->id;

        // The accountant closes November first: the month held FOR UPDATE, then closed.
        $holder = RaceHolder::start('payables_month_closed_holder', <<<'PHP'
            $pdo->prepare('select id from fiscal_periods where id = ? for update')->execute([$c['period']]);
            $pdo->prepare("update fiscal_periods set status = 'closed', closed_at = now(), closed_by_user_id = ?, updated_at = now() where id = ?")
                ->execute([$c['user'], $c['period']]);
            echo 'closed';
            PHP, ['school' => $r->school->id, 'period' => $november, 'user' => $r->accountant->id]);

        BillRace::actAs($r->principal, Role::Principal);
        $started = microtime(true);
        $approved = app(ApproveBill::class)->handle($bill);
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('closed')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($approved->status)->toBe(BillStatus::Approved)
            ->and($approved->entry_date?->toDateString())->toBe('2026-12-15')
            ->and($approved->bill_date->toDateString())->toBe('2026-11-20');
    });
});
