<?php

declare(strict_types=1);

use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankReconciliation;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\Queries\MatchReads;
use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Documents\MonthEndPack;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\PeriodStatus;
use App\Modules\Ledger\Queries\BalanceReads;
use App\Modules\Ledger\Queries\OpeningReads;
use App\Modules\Ledger\Reports\BalanceSheet;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\CashCount;
use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\Reports\ExpensesBySupplier;
use App\Modules\Payables\Reports\OwedBySupplier;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Database\Transactions;
use App\Platform\Money\Money;
use App\Platform\Reporting\ReportOutput;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoSeeder;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactionsManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActsInSchool;
use Tests\Support\DemoSeed;

/*
 * The demo's books (accounting plan G6): both demo schools get Payables and Banking, a year of bills, payments, petty
 * cash, transfers, bank charges and interest, a statement a month, reconciliations and closed months, all through the
 * real Actions. Seeded on 18 November 2026: the books switched over on 1 March, so March to September are closed and
 * October and November stay open.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-18 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * Every cell of the report $key for $params, as the screen and the PDF show it, in one string.
 *
 * @param  array<string, string>  $params
 */
function dbkReportText(string $key, array $params): string
{
    $table = app(ReportOutput::class)->table(app(ReportRegistry::class)->get($key), $params);
    $cells = [];
    foreach ($table['rows'] as $row) {
        foreach ($row as [$text]) {
            $cells[] = $text;
        }
    }

    return implode(' | ', $cells);
}

/**
 * What a school's books are, without ids or clock times: each account's debits and credits by code, every journal's
 * number, date, kind and amount, the voucher and bill numbers, the months' statuses, the statement lines and matches,
 * the reconciliations and the cash counts.
 *
 * @return array<string, mixed>
 */
function dbkBooks(School $school): array
{
    return inSchool($school, fn (): array => [
        'accounts' => dbRows('select a.code, sum(l.debit_amount)::bigint as debit, sum(l.credit_amount)::bigint as credit from journal_lines l join ledger_accounts a on a.id = l.account_id group by a.code order by a.code'),
        'journals' => dbRows('select j.journal_no, j.entry_date::text, j.kind, j.source_type, j.source_event, sum(l.debit_amount)::bigint as amount from journals j join journal_lines l on l.journal_id = j.id group by j.id order by j.journal_no'),
        'bills' => dbRows('select bill_date::text, supplier_bill_no, status, total_amount from bills order by bill_date, supplier_bill_no'),
        'payments' => dbRows('select voucher_no, paid_on::text, amount, withheld_amount, reference from bill_payments order by voucher_no'),
        'petty' => dbRows('select voucher_no, spent_on::text, amount from petty_cash_vouchers order by voucher_no'),
        'months' => dbRows('select starts_on::text, status from fiscal_periods order by starts_on'),
        'lines' => dbRows('select l.txn_date::text, l.description, l.reference, l.money_in_amount, l.money_out_amount, (select count(*) from bank_matches m where m.bank_statement_line_id = l.id and m.voided_at is null) as matches from bank_statement_lines l order by l.txn_date, l.line_no, l.money_in_amount, l.money_out_amount'),
        'reconciliations' => dbRows('select as_of::text, statement_balance_amount, ledger_balance_amount from bank_reconciliations order by as_of, statement_balance_amount'),
        'counts' => dbRows('select counted_on::text, counted_amount, ledger_amount from cash_counts order by counted_on, counted_amount'),
    ]);
}

/**
 * Why this exists: the test database has no statistics. Every row lives in the test's own open transaction, so no table
 * is ever analysed; with the RLS predicate the planner then takes every table for one row and nests sequential scans
 * through the cash flow's correlated read (CashFlowReads), for minutes on the demo's few hundred lines. Production
 * tables are analysed (autoanalyze after about fifty changed rows), and there the same read plans as a hash join and
 * runs in milliseconds (1.5 ms on the analysed dev demo; Phase G review M-1). So for the rest of the test's transaction
 * the planner is told not to nest loops, as statistics would tell it. It hides no product defect; the one window in
 * production is a restore or a large load read back before it is analysed (ANALYZE then; review M-1 a, go-live list).
 */
function dbkWithoutStatistics(): void
{
    DB::statement('set local enable_nestloop = off');
}

/**
 * What $school's reports show: the month-end pack of its latest closed month (every report in it, read as its
 * accountant) and the payables reports, as one string; its suppliers' names; its Bank of Bhutan balance; its debits
 * in all; and how many journal lines of another school it reads when it asks for them by school.
 *
 * @return array{text: string, suppliers: list<string>, bank: string, debits: mixed, foreign: mixed}
 */
function dbkReports(School $school): array
{
    return inSchool($school, function () use ($school): array {
        $month = FiscalPeriod::query()->where('status', PeriodStatus::Closed)->orderByDesc('starts_on')->firstOrFail();
        $access = app(SchoolAccess::class)->resolve(DemoSeeder::userFor('accounts@'.$school->slug.'.example'), $school);
        $text = [];
        foreach (app(MonthEndPack::class)->sections($month, $access) as $section) {
            foreach ($section['table']['rows'] ?? [] as $row) {
                foreach ($row as [$cell]) {
                    $text[] = $cell;
                }
            }
        }
        $text[] = dbkReportText(OwedBySupplier::KEY, []);
        $text[] = dbkReportText(ExpensesBySupplier::KEY, ['from' => '2026-03-01', 'to' => '2026-11-18']);
        $bank = LedgerAccount::query()->where('name', 'Bank of Bhutan')->sole();

        return [
            'text' => implode(' | ', $text),
            'suppliers' => array_values(Supplier::query()->orderBy('name')->get()->map(fn (Supplier $supplier): string => $supplier->name)->all()),
            // The bank as the pack's balance sheet shows it, at the month's end.
            'bank' => app(AccountTotals::class)->balance($bank->id, $month->ends_on)->format(),
            'debits' => dbRow('select sum(debit_amount)::bigint as debit from journal_lines')['debit'] ?? null,
            // RLS: nothing of the other school, even asked for by school.
            'foreign' => dbRow('select count(*) as n from journal_lines where school_id <> ?', [$school->id])['n'] ?? null,
        ];
    });
}

/** ledger:verify passes on the demo, for each school. */
function dbkVerifies(): void
{
    foreach ([DemoSeeder::PILOT, DemoSeeder::SECOND] as $slug) {
        expect(Artisan::call('ledger:verify', ['--school' => $slug]))->toBe(0, $slug.': '.Artisan::output());
    }
}

/** No report shows another school's figures. */
function dbkNoOtherSchool(School $pilot, School $second): void
{
    $a = dbkReports($pilot);
    $b = dbkReports($second);

    // Each school has suppliers of its own, and its reports name only them.
    expect($a['suppliers'])->not->toBe([])
        ->and($b['suppliers'])->not->toBe([])
        ->and(array_intersect($a['suppliers'], $b['suppliers']))->toBe([]);
    foreach ([[$a, $b], [$b, $a]] as [$here, $there]) {
        expect($here['text'])->toContain($here['suppliers'][0])->toContain($here['bank']);
        foreach ([...$there['suppliers'], $there['bank']] as $theirs) {
            expect($here['text'])->not->toContain($theirs);
        }
    }
    // Different books, and neither school reads a line of the other's.
    expect($a['bank'])->not->toBe($b['bank']);
    expect($a['debits'])->not->toBe($b['debits']);
    expect([$a['foreign'], $b['foreign']])->toBe([0, 0]);
}

/** The demo trial balance balances and the balance sheet balances, in each school. */
function dbkBalances(School $pilot, School $second): void
{
    foreach ([$pilot, $second] as $school) {
        inSchool($school, function () use ($school): void {
            $today = CarbonImmutable::parse('2026-11-18');
            $debits = Money::zero();
            $credits = Money::zero();
            foreach (BalanceReads::trialBalance(null, $today) as $row) {
                $debits = $debits->plus($row['debit']);
                $credits = $credits->plus($row['credit']);
            }
            $sheet = iterator_to_array(app(BalanceSheet::class)->rows(['as_of' => $today->toDateString()]), false);
            $last = $sheet[count($sheet) - 1]['amount'] ?? null;

            expect($debits->isPositive())->toBeTrue($school->slug)
                ->and($debits->format())->toBe($credits->format(), $school->slug)
                ->and($last instanceof Money ? $last->format() : null)->toBe(Money::zero()->format(), $school->slug)
                // The opening check is settled: every typed figure agrees and Opening balance equity is at nothing.
                ->and(OpeningReads::settled())->toBeTrue($school->slug)
                ->and(app(SchoolModules::class)->isOn('payables'))->toBeTrue()
                ->and(app(SchoolModules::class)->isOn('banking'))->toBeTrue()
                // Some bills were above the limit and approved by the principal; the rest were approved at submit.
                ->and(Bill::query()->whereColumn('decided_by_user_id', '<>', 'submitted_by_user_id')->count())->toBeGreaterThan(0)
                ->and(DB::table('bill_payments')->where('withheld_amount', '>', 0)->count())->toBeGreaterThan(0)
                ->and(DB::table('bill_payments')->where('withheld_amount', 0)->count())->toBeGreaterThan(0)
                ->and(DB::table('money_transfers')->count())->toBeGreaterThan(0)
                ->and(DB::table('bank_adjustments')->where('direction', 'money_in')->count())->toBeGreaterThan(0)
                ->and(DB::table('bank_adjustments')->where('direction', 'money_out')->count())->toBeGreaterThan(0)
                ->and(DB::table('budgets')->where('status', 'approved')->count())->toBe(1);
        });
    }
}

/** The demo has closed months, each with a completed reconciliation, and a month-end pack that renders. */
function dbkClosedMonthsAndPack(School $pilot, School $second): void
{
    foreach ([$pilot, $second] as $school) {
        inSchool($school, function () use ($school): void {
            $months = FiscalPeriod::query()->where('starts_on', '>=', '2026-03-01')->where('starts_on', '<=', '2026-11-01')->orderBy('starts_on')->get();
            $closed = $months->filter(fn (FiscalPeriod $month): bool => $month->status === PeriodStatus::Closed);
            $banks = BankAccount::query()->get();

            // Every month closed except the latest two.
            expect($closed->map(fn (FiscalPeriod $month): string => $month->starts_on->format('Y-m'))->values()->all())
                ->toBe(['2026-03', '2026-04', '2026-05', '2026-06', '2026-07', '2026-08', '2026-09'], $school->slug)
                ->and($banks)->toHaveCount(2);
            foreach ($closed as $month) {
                $end = $month->ends_on->toDateString();
                // Each bank reconciled as of the month's end, and still sound; the float counted and agreeing.
                foreach ($banks as $bank) {
                    $standing = BankReconciliation::query()->where('bank_account_id', $bank->id)->where('as_of', $end)->sole();
                    expect(app(MatchReads::class)->inDoubt($standing))->toBeFalse("{$school->slug} {$end}");
                }
                $count = CashCount::query()->where('counted_on', $end)->whereIn('money_account_id', LedgerAccount::query()->where('code', '1020')->select('id'))->sole();
                expect($count->counted_amount->format())->toBe($count->ledger_amount->format());
            }
            // A few lines of the latest month's statements are left unmatched for the accountant.
            $unmatched = fn (string $operator): int => BankStatementLine::query()->where('txn_date', $operator, '2026-11-01')
                ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('bank_matches as m')
                    ->whereColumn('m.bank_statement_line_id', 'bank_statement_lines.id')->whereNull('m.voided_at'))->count();
            expect($unmatched('>='))->toBeGreaterThanOrEqual(2)->toBeLessThanOrEqual(4)
                ->and($unmatched('<'))->toBe(0);

            // The month-end pack of the latest closed month renders, with every report in it.
            $accountant = DemoSeeder::userFor('accounts@'.$school->slug.'.example');
            $access = app(SchoolAccess::class)->resolve($accountant, $school);
            $latest = $closed->last() ?? throw new LogicException('No closed month.');
            $sections = app(MonthEndPack::class)->sections($latest, $access);
            // Every report is in it; the second school has no fees, so its fees outstanding is left out.
            $leftOut = array_values(array_map(fn (array $section): string => $section['key'], array_filter($sections, fn (array $section): bool => $section['left_out'] !== null)));
            expect($leftOut)->toBe(app(SchoolModules::class)->isOn('fees') ? [] : [MonthEndPack::OUTSTANDING])
                ->and(array_column($sections, 'key'))->toContain(MonthEndPack::RECONCILIATION)
                ->and(substr(app(MonthEndPack::class)->render($latest, $access, 'Demo'), 0, 5))->toBe('%PDF-');
        });
    }
}

it('the seeded demo: verify passes, the books balance, no report shows the other school, closed months and the pack', function (): void {
    // One seed for every check that only reads it (Phase G review M-2): each block names what it checks.
    [$pilot, $second] = DemoSeed::run();

    dbkVerifies();
    dbkBalances($pilot, $second);
    dbkWithoutStatistics();
    dbkNoOtherSchool($pilot, $second);
    dbkClosedMonthsAndPack($pilot, $second);
});

it('seeding twice gives the same books', function (): void {
    // The first seed inside a savepoint that is rolled back, so the second starts from the same empty database. While
    // it runs, the savepoint stands in for the test's wrapping transaction: after-commit work (dues generated after a
    // plan is set, the matcher after an import) runs when an Action commits into it, as it does into the wrapper.
    $connection = DB::connection();
    $wrapper = app('db.transactions');
    $baseline = DB::transactionLevel();
    $savepoint = new class([$connection->getName()]) extends DatabaseTransactionsManager
    {
        public function afterCommitCallbacksShouldBeExecuted($level): bool
        {
            return $level === 2;
        }
    };
    app()->instance('db.transactions', $savepoint);
    $connection->setTransactionManager($savepoint);
    DB::beginTransaction();
    Transactions::useTestBaseline(DB::transactionLevel());
    try {
        [$pilot, $second] = DemoSeed::run();
        $first = [dbkBooks($pilot), dbkBooks($second)];
    } finally {
        Transactions::useTestBaseline($baseline);
        DB::rollBack();
        app()->instance('db.transactions', $wrapper);
        $connection->setTransactionManager($wrapper);
    }
    expect(DB::transactionLevel())->toBe($baseline)
        ->and(School::query()->where('slug', DemoSeeder::PILOT)->exists())->toBeFalse();

    [$pilot, $second] = DemoSeed::run();
    $again = [dbkBooks($pilot), dbkBooks($second)];
    expect($first[0]['journals'])->not->toBe([])
        ->and($again)->toBe($first);

    // A third run finds the seed finished and writes nothing.
    DemoSeed::run();
    expect([dbkBooks($pilot), dbkBooks($second)])->toBe($first);
});
