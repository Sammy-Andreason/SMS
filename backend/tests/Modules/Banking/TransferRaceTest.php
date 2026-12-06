<?php

declare(strict_types=1);

use App\Modules\Banking\Models\MoneyTransfer;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Queries\BalanceLocks;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Banking;
use Tests\Support\BillRace;
use Tests\Support\LedgerChart;
use Tests\Support\PettyCash;
use Tests\Support\RaceHolder;

/*
 * A petty cash voucher and a transfer out of the same float at the same moment (plan F1, ruling over M7; Review Focus
 * 8), on two real connections: the other side is a RaceHolder that takes the float's balance lock
 * (MoneyAccounts::lockBalance, the Ledger's key BalanceLocks::key), as RecordPettyCashVoucher does, and spends most of
 * the float in SQL, holding the lock until it commits. The transfer waits on the lock, then reads the balance the
 * voucher left: too little, so it is refused and nothing of it is written.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('a voucher and a transfer out at once cannot overdraw the float between them', function (): void {
    BillRace::run(function (BillRace $r): void {
        PettyCash::fund(1_000);
        $november = FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole();

        // The voucher: Nu. 900 out of the float, under the float's lock, held until it commits.
        $holder = RaceHolder::start('banking_transfer_float_holder', <<<'PHP'
            $pdo->prepare('select pg_advisory_xact_lock(hashtext(?))')->execute([$c['key']]);
            $pdo->prepare("insert into journals (id, school_id, journal_no, journal_seq, entry_date, fiscal_year_id, fiscal_period_id, kind, description, source_type, source_id, source_event, total_amount, posted_at, payload_hash, created_at, updated_at) values (?, ?, 'JV-RACE-3', 999997, '2026-11-15', ?, ?, 'normal', 'Race', 'tests.race', ?, 'recorded', 90000, now(), 'hash', now(), now())")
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
        $refused = refusedWith(fn () => Banking::transfer('1020', '1100', 500, description: 'Back to the bank'));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('spent')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refused)->toBe('amount|banking.transfer.float_overdrawn')
            ->and(MoneyTransfer::query()->count())->toBe(0)
            ->and(DB::table('journals')->where('source_type', 'banking.transfer')->count())->toBe(0)
            ->and(PettyCash::balance()->format())->toBe('Nu. 100.00');
    });
});
