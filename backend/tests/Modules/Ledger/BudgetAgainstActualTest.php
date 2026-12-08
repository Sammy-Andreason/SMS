<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ApproveBudget;
use App\Modules\Ledger\Actions\CopyBudget;
use App\Modules\Ledger\Actions\SubmitBudget;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Queries\BalanceReads;
use App\Modules\Ledger\Queries\BudgetReads;
use App\Modules\Ledger\Reports\BudgetAgainstActual;
use App\Modules\Ledger\Reports\IncomeAndExpenditure;
use App\Modules\Ledger\Reports\LedgerReport;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\Budgets;
use Tests\Support\Postings;

/*
 * Budget against actual (design 3.13, 8.1; D49; plan G3): per income and expense account, the month's budget, actual
 * and variance (actual less budget), and the year to date the same, with totals and the surplus. The actuals are the
 * ledger's; the budget is the year's approved one in force. Income and expenditure shows the budget and the variance
 * beside its own range.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-11-20 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * A school with its 2027 books and these postings, its principal, and its accountant signed in. The usual budget
 * (fees Nu. 1,200,000 and salaries Nu. 600,000 for the year, stationery Nu. 5,000 in January and Nu. 7,000 in
 * February) is approved when $approve.
 *
 * @return array{School, User, User}
 */
function baaBooks(bool $approve = true): array
{
    $school = School::factory()->create();
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    booksOf($school);
    ActsInSchool::signedIn($school, $accountant);

    $pema = (string) Str::uuid7();
    Postings::post(Postings::charge($pema, 15_000_000, '2027-02-05'));
    Postings::post(Postings::charge($pema, 12_000_000, '2027-03-05'));
    Postings::post(Postings::request([Postings::line('5010', Side::Debit, 4_800_000), Postings::line('1100', Side::Credit, 4_800_000)], '2027-03-10'));
    Postings::post(Postings::request([Postings::line('5120', Side::Debit, 600_000), Postings::line('1100', Side::Credit, 600_000)], '2027-01-20'));
    Postings::post(Postings::request([Postings::line('5220', Side::Debit, 100_000), Postings::line('1100', Side::Credit, 100_000)], '2027-03-31'));
    // After the month: in neither column.
    Postings::post(Postings::request([Postings::line('5110', Side::Debit, 9_900_000), Postings::line('1100', Side::Credit, 9_900_000)], '2027-04-01'));

    if ($approve) {
        $budget = Budgets::submitted();
        ActsInSchool::signedIn($school, $principal);
        app(ApproveBudget::class)->handle($budget);
        ActsInSchool::signedIn($school, $accountant);
    }

    return [$school, $accountant, $principal];
}

/**
 * The rows of report $key for $params.
 *
 * @param  array<string, string>  $params
 * @return list<array<string, mixed>>
 */
function baaRows(string $key, array $params): array
{
    return iterator_to_array(app(ReportRegistry::class)->get($key)->rows($params), false);
}

/**
 * Each row of $rows as its kind, code, name and the figures in $columns, as short text (null for no figure).
 *
 * @param  list<array<string, mixed>>  $rows
 * @param  list<string>  $columns
 * @return list<list<string|null>>
 */
function baaTable(array $rows, array $columns): array
{
    return array_map(fn (array $row): array => [
        is_string($row['row_kind'] ?? null) ? $row['row_kind'] : null,
        is_string($row['code'] ?? null) ? $row['code'] : null,
        is_string($row['name'] ?? null) ? $row['name'] : null,
        ...array_map(fn (string $column): ?string => ($row[$column] ?? null) instanceof Money ? $row[$column]->formatShort() : null, $columns),
    ], $rows);
}

/**
 * Income and expenditure's $rows by name, each as baaTable gives it with this period, the comparison, the budget and
 * the variance.
 *
 * @param  list<array<string, mixed>>  $rows
 * @return array<string, list<string|null>>
 */
function baaByName(array $rows): array
{
    return array_combine(array_map(fn (array $row): string => is_string($row['name'] ?? null) ? $row['name'] : '', $rows), baaTable($rows, ['amount', 'comparison', 'budget', 'variance']));
}

/** The month, then the year to date: budget, actual, variance. */
const BAA_COLUMNS = ['month_budget', 'month_actual', 'month_variance', 'ytd_budget', 'ytd_actual', 'ytd_variance'];

it('actuals equal the ledger', function (): void {
    baaBooks();
    $rows = baaRows(BudgetAgainstActual::KEY, ['year' => Budgets::year()->id, 'month' => '2027-03']);

    $group = fn (string $name): string => (string) __('ledger.statement.group_total', ['name' => $name]);
    expect(baaTable($rows, BAA_COLUMNS))->toBe([
        ['heading', null, __('ledger.statement.heading.income'), null, null, null, null, null, null],
        ['heading', '4000', 'Fee income', null, null, null, null, null, null],
        ['line', '4010', 'Tuition fees', '100,000', '120,000', '20,000', '300,000', '270,000', '-30,000'],
        ['total', null, $group('Fee income'), '100,000', '120,000', '20,000', '300,000', '270,000', '-30,000'],
        ['total', null, __('ledger.statement.total.income'), '100,000', '120,000', '20,000', '300,000', '270,000', '-30,000'],
        ['heading', null, __('ledger.statement.heading.expense'), null, null, null, null, null, null],
        ['heading', '5000', 'Staff costs', null, null, null, null, null, null],
        ['line', '5010', 'Salaries', '50,000', '48,000', '-2,000', '150,000', '48,000', '-102,000'],
        ['total', null, $group('Staff costs'), '50,000', '48,000', '-2,000', '150,000', '48,000', '-102,000'],
        ['heading', '5100', 'Teaching and learning', null, null, null, null, null, null],
        ['line', '5120', 'Stationery and printing', '0', '0', '0', '12,000', '6,000', '-6,000'],
        ['total', null, $group('Teaching and learning'), '0', '0', '0', '12,000', '6,000', '-6,000'],
        ['heading', '5200', 'Premises', null, null, null, null, null, null],
        ['line', '5220', 'Electricity and water', '0', '1,000', '1,000', '0', '1,000', '1,000'],
        ['total', null, $group('Premises'), '0', '1,000', '1,000', '0', '1,000', '1,000'],
        ['total', null, __('ledger.statement.total.expense'), '50,000', '49,000', '-1,000', '162,000', '55,000', '-107,000'],
        ['total', null, __('ledger.statement.surplus'), '50,000', '71,000', '21,000', '138,000', '215,000', '77,000'],
    ]);

    // The actual columns are the ledger's: the trial balance's income and expense lines over the month and the year to date.
    foreach (['month_actual' => '2027-03-01', 'ytd_actual' => '2027-01-01'] as $column => $from) {
        $income = $expense = Money::zero();
        foreach (BalanceReads::trialBalance(CarbonImmutable::parse($from), CarbonImmutable::parse('2027-03-31')) as $line) {
            match ($line['type']) {
                AccountType::Income => $income = $income->plus($line['credit'])->minusAllowingNegative($line['debit']),
                AccountType::Expense => $expense = $expense->plus($line['debit'])->minusAllowingNegative($line['credit']),
                default => null,
            };
        }
        $byName = array_column($rows, $column, 'name');
        expect($byName[__('ledger.statement.total.income')])->toEqual($income)
            ->and($byName[__('ledger.statement.total.expense')])->toEqual($expense);
    }

    expect(app(ReportRegistry::class)->get(BudgetAgainstActual::KEY)->period(['year' => Budgets::year()->id, 'month' => '2027-03']))
        ->toContain('March 2027')->toContain('Budget 2027');
});

it('reads only the approved budget in force, and shows no budget where there is none', function (): void {
    [$school, $accountant, $principal] = baaBooks();
    $revision = app(CopyBudget::class)->handle(BudgetReads::approved(Budgets::year()) ?? throw new LogicException('No budget.'));
    app(SubmitBudget::class)->handle(Budgets::save([Budgets::yearly('4010', 2_400_000)], name: 'Budget 2027 revised', budget: $revision));
    $march = ['year' => Budgets::year()->id, 'month' => '2027-03'];
    $tuition = fn (): array => array_slice(baaTable(baaRows(BudgetAgainstActual::KEY, $march), BAA_COLUMNS)[2], 3);

    // Waiting: the approved one still counts.
    expect($tuition())->toBe(['100,000', '120,000', '20,000', '300,000', '270,000', '-30,000']);
    ActsInSchool::signedIn($school, $principal);
    app(ApproveBudget::class)->handle($revision, replace: true);
    expect($tuition())->toBe(['200,000', '120,000', '-80,000', '600,000', '270,000', '-330,000']);

    // A school with no approved budget: the actuals alone.
    ActsInSchool::none();
    baaBooks(approve: false);
    $rows = baaRows(BudgetAgainstActual::KEY, $march);
    expect(array_slice(baaTable($rows, BAA_COLUMNS)[2], 3))->toBe([null, '120,000', null, null, '270,000', null])
        ->and(app(ReportRegistry::class)->get(BudgetAgainstActual::KEY)->period($march))->toContain(__('ledger.budget.none_approved'));
});

it('fills in the financial year and the month', function (): void {
    baaBooks();

    // Today's year and month; a month outside the year is today's month again; another school's year is not read.
    expect(LedgerReport::resolve(BudgetAgainstActual::KEY, []))->toBe(['year' => Budgets::year()->id, 'month' => '2027-11'])
        ->and(LedgerReport::resolve(BudgetAgainstActual::KEY, ['year' => Budgets::year()->id, 'month' => '2028-02']))->toBe(['year' => Budgets::year()->id, 'month' => '2027-11'])
        ->and(LedgerReport::resolve(BudgetAgainstActual::KEY, ['year' => (string) Str::uuid7(), 'month' => 'March']))->toBe(['year' => Budgets::year()->id, 'month' => '2027-11'])
        ->and(LedgerReport::resolve(BudgetAgainstActual::KEY, ['year' => Budgets::year()->id, 'month' => '2027-03']))->toBe(['year' => Budgets::year()->id, 'month' => '2027-03']);
});

it('income and expenditure shows the budget and the variance beside its range', function (): void {
    baaBooks();

    $rows = baaRows(IncomeAndExpenditure::KEY, ['from' => '2027-03-01', 'to' => '2027-03-31']);
    $march = baaByName($rows);
    expect(array_slice($march['Tuition fees'], 3))->toBe(['120,000', null, '100,000', '20,000'])
        ->and(array_slice($march['Salaries'], 3))->toBe(['48,000', null, '50,000', '-2,000'])
        ->and(array_slice($march[(string) __('ledger.statement.surplus')], 3))->toBe(['71,000', null, '50,000', '21,000']);

    // A range touching part of a month takes that month's whole budget: here March and April; with a comparison too.
    $rows = baaRows(IncomeAndExpenditure::KEY, ['from' => '2027-03-15', 'to' => '2027-04-10', 'compare' => 'previous_year']);
    expect(array_slice(baaByName($rows)['Tuition fees'], 3))->toBe(['0', '0', '200,000', '-200,000']);

    // Where no approved budget covers the range: no budget, no variance.
    $rows = baaRows(IncomeAndExpenditure::KEY, ['from' => '2026-12-01', 'to' => '2026-12-31']);
    expect(array_filter(array_map(fn (array $row): mixed => $row['budget'] ?? $row['variance'] ?? null, $rows)))->toBe([]);
});

it('says which way the variance runs on every variance column (G3 review M-2)', function (): void {
    // Actual less budget: above nothing is more income, or more spending, than planned.
    foreach (['ledger.budget.column.month_variance', 'ledger.budget.column.ytd_variance', 'ledger.statement.variance'] as $key) {
        expect(__($key))->toContain('actual less budget');
    }
});
