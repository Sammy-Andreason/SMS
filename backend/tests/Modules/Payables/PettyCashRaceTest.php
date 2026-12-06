<?php

declare(strict_types=1);

use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Queries\BalanceLocks;
use App\Modules\Payables\Actions\Input\CheckedPettyCashVoucher;
use App\Modules\Payables\Actions\RecordCashCount;
use App\Modules\Payables\Actions\VoidPettyCashVoucher;
use App\Modules\Payables\Models\PettyCashVoucher;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BillRace;
use Tests\Support\LedgerChart;
use Tests\Support\PettyCash;
use Tests\Support\RaceHolder;

/*
 * Two vouchers from one float at the same moment (plan E4, M7; Review Focus 8), on two real connections: the other
 * side is a RaceHolder that takes the float's balance lock (MoneyAccounts::lockBalance, the Ledger's key
 * BalanceLocks::key) and spends most of the float in SQL (a journal crediting petty cash), holding the lock until it
 * commits. The voucher waits on the lock, then reads the balance the first committed: too little is left, so it is
 * refused and nothing of it is written.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('two vouchers at once cannot overdraw the float between them', function (): void {
    BillRace::run(function (BillRace $r): void {
        PettyCash::fund(1_000);
        $november = FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole();

        // The other voucher: Nu. 900 out of the float, under the float's lock, held until it commits.
        $holder = RaceHolder::start('payables_petty_cash_holder', <<<'PHP'
            $pdo->prepare('select pg_advisory_xact_lock(hashtext(?))')->execute([$c['key']]);
            $pdo->prepare("insert into journals (id, school_id, journal_no, journal_seq, entry_date, fiscal_year_id, fiscal_period_id, kind, description, source_type, source_id, source_event, total_amount, posted_at, payload_hash, created_at, updated_at) values (?, ?, 'JV-RACE-1', 999999, '2026-11-15', ?, ?, 'normal', 'Race', 'tests.race', ?, 'recorded', 90000, now(), 'hash', now(), now())")
                ->execute([$c['journal'], $c['school'], $c['year'], $c['period'], $c['source']]);
            $line = $pdo->prepare('insert into journal_lines (id, school_id, journal_id, line_no, account_id, debit_amount, credit_amount, created_at, updated_at) values (?, ?, ?, ?, ?, ?, ?, now(), now())');
            $line->execute([$c['first'], $c['school'], $c['journal'], 1, $c['expense'], 90000, 0]);
            $line->execute([$c['second'], $c['school'], $c['journal'], 2, $c['float'], 0, 90000]);
            echo 'spent';
            PHP, [
            'school' => $r->school->id, 'key' => BalanceLocks::key(PettyCash::account()),
            'journal' => (string) Str::uuid7(), 'source' => (string) Str::uuid7(), 'first' => (string) Str::uuid7(), 'second' => (string) Str::uuid7(),
            'year' => $november->fiscal_year_id, 'period' => $november->id,
            'expense' => LedgerChart::account('5120')->id, 'float' => PettyCash::account(),
        ]);

        $started = microtime(true);
        $refused = refusedWith(fn () => PettyCash::spend(500));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('spent')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refused)->toBe('amount|payables.petty_cash.overdrawn')
            ->and(PettyCashVoucher::query()->count())->toBe(0)
            ->and(DB::table('journals')->where('source_type', 'payables.petty_cash_voucher')->count())->toBe(0)
            ->and(PettyCash::balance()->format())->toBe('Nu. 100.00');
    });
});

it('a double submit whose first copy commits while the second inserts records one voucher', function (): void {
    BillRace::run(function (BillRace $r): void {
        PettyCash::fund(1_000);
        $id = (string) Str::uuid7();
        $expense = LedgerChart::account('5120')->id;
        $hash = CheckedPettyCashVoucher::of($id, PettyCash::account(), CarbonImmutable::parse('2026-11-15'), 'Norbu Traders', 'Printer paper', $expense, Money::ngultrum(500), false)->hash();

        // The first copy of the form: its voucher row written under the form's id, not yet committed, outside the
        // petty cash lock, so the second copy finds nothing under the id and meets the row only at its own insert.
        $holder = RaceHolder::start('payables_petty_cash_replay_holder', <<<'PHP'
            $pdo->prepare("insert into petty_cash_vouchers (id, school_id, petty_cash_account_id, voucher_no, spent_on, entry_date, payee, description, expense_account_id, amount, recorded_by_user_id, recorded_at, payload_hash, created_at, updated_at)
                values (?, ?, ?, 'PC-RACE-1', '2026-11-15', '2026-11-15', 'Norbu Traders', 'Printer paper', ?, 50000, ?, now(), ?, now(), now())")
                ->execute([$c['id'], $c['school'], $c['float'], $c['expense'], $c['user'], $c['hash']]);
            echo 'written';
            PHP, ['school' => $r->school->id, 'id' => $id, 'float' => PettyCash::account(), 'expense' => $expense, 'user' => $r->other->id, 'hash' => $hash]);

        $started = microtime(true);
        $voucher = PettyCash::spend(500, '2026-11-15', $id);
        $waited = microtime(true) - $started;

        // The insert waited on the first copy's row, broke the id key, and FormId::answer returned the first copy.
        expect($holder->output())->toBe('written')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($voucher->id)->toBe($id)
            ->and($voucher->voucher_no)->toBe('PC-RACE-1')
            ->and(PettyCashVoucher::query()->count())->toBe(1)
            ->and(DB::table('journals')->where('source_type', 'payables.petty_cash_voucher')->count())->toBe(0);
    });
});

it('a close that commits between a void\'s start and its lock gives a reversal dated today, never a refusal (review I3)', function (): void {
    Carbon::setTestNow('2026-11-20 10:00:00');
    BillRace::run(function (BillRace $r): void {
        PettyCash::fund(1_000);
        $voucher = PettyCash::spend(400, '2026-11-20');
        Carbon::setTestNow('2026-12-15 10:00:00');
        $november = FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole()->id;

        // The accountant closes November as the void begins: the month held FOR UPDATE, then closed, held a second.
        $holder = RaceHolder::start('payables_void_month_closed_holder', <<<'PHP'
            $pdo->prepare('select id from fiscal_periods where id = ? for update')->execute([$c['period']]);
            $pdo->prepare("update fiscal_periods set status = 'closed', closed_at = now(), closed_by_user_id = ?, updated_at = now() where id = ?")
                ->execute([$c['user'], $c['period']]);
            echo 'closed';
            PHP, ['school' => $r->school->id, 'period' => $november, 'user' => $r->accountant->id]);

        BillRace::actAs($r->principal, Role::Principal);
        $started = microtime(true);
        $voided = app(VoidPettyCashVoucher::class)->handle($voucher, 'Entered twice');
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('closed')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($voided->voided_at)->not->toBeNull()
            ->and(DB::table('journals')->where('source_type', 'payables.petty_cash_voucher')->where('source_id', $voucher->id)->where('source_event', VoidPettyCashVoucher::EVENT)->value('entry_date'))->toBe('2026-12-15');
    });
});

it('a cash count taken while a voucher saves waits for it, so its ledger figure holds the voucher wholly (review m14)', function (): void {
    BillRace::run(function (BillRace $r): void {
        PettyCash::fund(1_000);
        $november = FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole();

        // A voucher of Nu. 900 out of the float, under the float's balance lock, held until it commits.
        $holder = RaceHolder::start('payables_count_voucher_holder', <<<'PHP'
            $pdo->prepare('select pg_advisory_xact_lock(hashtext(?))')->execute([$c['key']]);
            $pdo->prepare("insert into journals (id, school_id, journal_no, journal_seq, entry_date, fiscal_year_id, fiscal_period_id, kind, description, source_type, source_id, source_event, total_amount, posted_at, payload_hash, created_at, updated_at) values (?, ?, 'JV-RACE-2', 999998, '2026-11-15', ?, ?, 'normal', 'Race', 'tests.race', ?, 'recorded', 90000, now(), 'hash', now(), now())")
                ->execute([$c['journal'], $c['school'], $c['year'], $c['period'], $c['source']]);
            $line = $pdo->prepare('insert into journal_lines (id, school_id, journal_id, line_no, account_id, debit_amount, credit_amount, created_at, updated_at) values (?, ?, ?, ?, ?, ?, ?, now(), now())');
            $line->execute([$c['first'], $c['school'], $c['journal'], 1, $c['expense'], 90000, 0]);
            $line->execute([$c['second'], $c['school'], $c['journal'], 2, $c['float'], 0, 90000]);
            echo 'spent';
            PHP, [
            'school' => $r->school->id, 'key' => BalanceLocks::key(PettyCash::account()),
            'journal' => (string) Str::uuid7(), 'source' => (string) Str::uuid7(), 'first' => (string) Str::uuid7(), 'second' => (string) Str::uuid7(),
            'year' => $november->fiscal_year_id, 'period' => $november->id,
            'expense' => LedgerChart::account('5120')->id, 'float' => PettyCash::account(),
        ]);

        $started = microtime(true);
        $count = app(RecordCashCount::class)->handle(PettyCash::account(), CarbonImmutable::parse('2026-11-15'), Money::ngultrum(100), null);
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('spent')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($count->ledger_amount->format())->toBe('Nu. 100.00')
            ->and($count->ledger_below_nothing)->toBeFalse();
    });
});
