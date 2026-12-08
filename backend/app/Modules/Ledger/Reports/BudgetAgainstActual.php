<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Reports;

use App\Modules\Ledger\Calculation\StatementRows;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\Queries\BudgetReads;
use App\Modules\Ledger\Queries\StatementReads;
use App\Modules\Ledger\Support\LedgerText;
use App\Platform\Money\Money;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Table\Column;
use Illuminate\Support\Str;

/**
 * Budget against actual (design 3.13, 8.1; D49; plan G3): for a financial year (`year`, its id) and one of its months
 * (`month`, `YYYY-MM`), each income and expense account under its groups (StatementRows) with the month's budget, actual
 * and variance, then the year to date to the end of that month the same; totals per group and type, and the surplus.
 * The budget is the year's in force (BudgetReads: approved, not replaced), a yearly line spread over the months; the
 * actual is the ledger's (StatementReads::movement, every journal); the variance is actual less budget, so above
 * nothing is more income, or more spending, than planned. With no budget in force the budget and variance columns are
 * empty. Nothing is stored.
 *
 * @phpstan-import-type StatementRow from StatementRows
 */
final class BudgetAgainstActual extends LedgerReport
{
    public const string KEY = 'ledger.budget_against_actual';

    private const array TYPES = [AccountType::Income, AccountType::Expense];

    /** The report's figure columns, in the order StatementRows is given them. */
    private const array FIGURES = ['month_budget', 'month_actual', 'month_variance', 'ytd_budget', 'ytd_actual', 'ytd_variance'];

    public function period(array $params): string
    {
        $year = self::fiscalYear($params);
        if ($year === null) {
            return (string) __('ledger.budget.no_year');
        }
        $month = self::monthOf($params, $year);

        return (string) __('ledger.budget.against_period', [
            'month' => $month === null ? '' : LedgerText::month($month->starts_on),
            'year' => $year->name,
            'budget' => BudgetReads::approved($year)->name ?? __('ledger.budget.none_approved'),
        ]);
    }

    public function columns(): array
    {
        return [
            Column::make('code', 'ledger.books.code'),
            Column::make('name', 'ledger.books.account'),
            ...array_map(fn (string $figure): Column => Column::make($figure, 'ledger.budget.column.'.$figure), self::FIGURES),
        ];
    }

    public function rows(array $params): iterable
    {
        $year = self::fiscalYear($params);
        $month = $year === null ? null : self::monthOf($params, $year);
        if ($year === null || $month === null) {
            return [];
        }

        $budget = BudgetReads::approved($year);
        $hasBudget = $budget !== null;
        $byMonth = $budget === null ? [] : BudgetReads::figures($budget);
        $toDate = array_flip(BudgetReads::ids(FiscalPeriod::query()->where('fiscal_year_id', $year->id)->where('starts_on', '<=', $month->starts_on->toDateString())->get()));
        $monthBudget = $ytdBudget = [];
        foreach ($byMonth as $accountId => $figures) {
            if (isset($figures[$month->id])) {
                $monthBudget[$accountId] = $figures[$month->id];
            }
            $ytdBudget[$accountId] = Money::sum(array_intersect_key($figures, $toDate));
        }
        $monthActual = StatementReads::movement($month->starts_on, $month->ends_on, self::TYPES);
        $ytdActual = StatementReads::movement($year->starts_on, $month->ends_on, self::TYPES);

        $columns = [$monthBudget, $monthActual, StatementRows::variance($monthActual, $monthBudget), $ytdBudget, $ytdActual, StatementRows::variance($ytdActual, $ytdBudget)];
        $accounts = StatementReads::accounts(self::TYPES);
        $types = array_column($accounts, 'type', 'id');
        $rows = array_map(fn (array $row): array => self::row($row, $hasBudget), StatementRows::grouped($accounts, ...$columns));

        // Surplus (deficit): income less expenditure, per column (for the variance, the surplus's own variance).
        $rows[] = self::row(['row_kind' => 'total', 'code' => null, 'label' => (string) __('ledger.statement.surplus'), 'amounts' => StatementRows::surplus($columns, $types)], $hasBudget);

        return $rows;
    }

    /**
     * The financial year $params['year'] names (one of the school's), else the one today falls in, else none (no books).
     *
     * @param  array<string, mixed>  $params
     */
    public static function fiscalYear(array $params): ?FiscalYear
    {
        $id = $params['year'] ?? null;
        $named = is_string($id) && Str::isUuid($id) ? FiscalYear::query()->find($id) : null;
        if ($named !== null) {
            return $named;
        }
        $start = StatementReads::yearStart(app(SchoolClock::class)->today());

        return $start === null ? null : FiscalYear::query()->where('starts_on', $start->toDateString())->first();
    }

    /**
     * The month of $year that $params['month'] (`YYYY-MM`) names, else today's month while $year has it, else the
     * year's last month once it is over, or its first before it begins.
     *
     * @param  array<string, mixed>  $params
     */
    public static function month(array $params, FiscalYear $year): ?string
    {
        return self::monthOf($params, $year)?->starts_on->format('Y-m');
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private static function monthOf(array $params, FiscalYear $year): ?FiscalPeriod
    {
        $periods = FiscalPeriod::query()->where('fiscal_year_id', $year->id)->orderBy('starts_on')->get();
        $named = $params['month'] ?? null;
        $today = app(SchoolClock::class)->today()->toDateString();
        foreach ($periods as $period) {
            if (is_string($named) && $period->starts_on->format('Y-m') === $named) {
                return $period;
            }
        }
        foreach ($periods as $period) {
            if ($period->starts_on->toDateString() <= $today && $today <= $period->ends_on->toDateString()) {
                return $period;
            }
        }

        return $year->ends_on->toDateString() < $today ? $periods->last() : $periods->first();
    }

    /**
     * A statement row as the report's row; with no budget in force the budget and variance figures are left empty.
     *
     * @param  StatementRow  $row
     * @return array<string, Money|string|null>
     */
    private static function row(array $row, bool $hasBudget): array
    {
        $out = ['row_kind' => $row['row_kind'], 'code' => $row['code'], 'name' => $row['label']];
        foreach (self::FIGURES as $index => $figure) {
            $out[$figure] = $hasBudget || str_ends_with($figure, '_actual') ? ($row['amounts'][$index] ?? null) : null;
        }

        return $out;
    }
}
