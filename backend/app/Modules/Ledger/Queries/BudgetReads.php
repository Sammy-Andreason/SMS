<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries;

use App\Modules\Ledger\BudgetStatus;
use App\Modules\Ledger\Calculation\AccumulatedSurplus;
use App\Modules\Ledger\Calculation\BudgetSpread;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\Budget;
use App\Modules\Ledger\Models\BudgetLine;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\FiscalYear;
use App\Platform\Authorization\AccessContext;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The reads of budgets (design 3.13, 8.1; D49; plan G3): the year's budget in force, its figures by account and month,
 * the budgets waiting for the signed-in user's decision, and the lock that serialises approvals within a year. Nothing
 * is stored but the lines: a yearly line is spread over the months as it is read (BudgetSpread).
 */
final class BudgetReads
{
    /** The budget in force for $year (approved, not replaced by a revision), or null. */
    public static function approved(FiscalYear $year): ?Budget
    {
        return Budget::query()->where('fiscal_year_id', $year->id)->where('status', BudgetStatus::Approved)->whereNull('superseded_at')->first();
    }

    /**
     * The year's budget in force by account and month: each account's figure (on its normal side; a deduction below
     * nothing) by fiscal period id, a yearly line spread over the year's months, the remainder in the last (D49). A
     * month with no figure is left out; with no budget in force, nothing.
     *
     * @return array<string, array<string, Money>>
     */
    public static function byAccountAndMonth(FiscalYear $year): array
    {
        $budget = self::approved($year);

        return $budget === null ? [] : self::figures($budget);
    }

    /**
     * $budget's figures by account and month, as byAccountAndMonth() reads them for its year's budget in force: for a
     * caller that has already read the budget.
     *
     * @return array<string, array<string, Money>>
     */
    public static function figures(Budget $budget): array
    {
        $months = self::ids(FiscalPeriod::query()->where('fiscal_year_id', $budget->fiscal_year_id)->orderBy('starts_on')->get());
        $figures = [];
        foreach (BudgetLine::query()->where('budget_id', $budget->id)->get() as $line) {
            if ($line->fiscal_period_id !== null) {
                $figures[$line->account_id][$line->fiscal_period_id] = $line->figure();

                continue;
            }
            foreach (BudgetSpread::monthly($line->figure(), count($months)) as $index => $figure) {
                $figures[$line->account_id][$months[$index]] = $figure;
            }
        }

        return $figures;
    }

    /**
     * The budget for the months $from to $to touch: each account's figure summed over every month of the books that
     * overlaps the range, from each year's budget in force (a range touching part of a month takes that month's whole
     * figure). Null when no budget in force covers any of those months.
     *
     * @return array<string, Money>|null
     */
    public static function forRange(CarbonImmutable $from, CarbonImmutable $to): ?array
    {
        $budgets = Budget::query()
            ->whereIn('fiscal_year_id', FiscalYear::query()->where('starts_on', '<=', $to->toDateString())->where('ends_on', '>=', $from->toDateString())->select('id'))
            ->where('status', BudgetStatus::Approved)->whereNull('superseded_at')
            ->get();
        $months = self::ids(FiscalPeriod::query()->where('starts_on', '<=', $to->toDateString())->where('ends_on', '>=', $from->toDateString())->get());

        $total = null;
        foreach ($budgets as $budget) {
            $total ??= [];
            foreach (self::figures($budget) as $accountId => $byMonth) {
                $inRange = array_intersect_key($byMonth, array_flip($months));
                if ($inRange !== []) {
                    $total[$accountId] = ($total[$accountId] ?? Money::zero())->plus(Money::sum($inRange));
                }
            }
        }

        return $total;
    }

    /**
     * The budgets waiting for the signed-in user's decision: submitted and never one they made (Budget::awaitingDecisionBy,
     * the one rule), and none at all without ledger.budget.approve. The approvals screen lists them; the approvals inbox
     * counts them (Approvals\BudgetsQueue).
     *
     * @return Builder<Budget>
     */
    public static function waiting(): Builder
    {
        $access = AccessContext::current();
        if ($access === null || ! AccessContext::currentCan(LedgerPermission::BUDGET_APPROVE)) {
            return Budget::query()->whereKey([]);
        }

        return Budget::query()->awaitingDecisionBy($access->userId);
    }

    /**
     * The ids of $periods, in their order (BudgetAgainstActual's too).
     *
     * @param  Collection<int, FiscalPeriod>  $periods
     * @return list<string>
     */
    public static function ids(Collection $periods): array
    {
        return array_values($periods->map(fn (FiscalPeriod $period): string => $period->id)->all());
    }

    /**
     * Holds the approvals lock of financial year $fiscalYearId until the transaction ends (a transaction advisory lock),
     * so two approvals for one year are decided one after the other: the second sees the first's budget in force.
     */
    public static function lockYear(string $fiscalYearId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['ledger_budget_year:'.$fiscalYearId]);
    }

    /**
     * What $row plans: its income lines added up (a deduction, such as fee concessions, below nothing), its expenditure
     * lines added up, and the surplus, income less expenditure (the lines and their accounts loaded with $row).
     *
     * @return array{income: Money, expenditure: Money, surplus: Money}
     */
    public static function planned(Budget $row): array
    {
        $byType = [AccountType::Income->value => [], AccountType::Expense->value => []];
        foreach ($row->lines as $line) {
            $byType[$line->account->type->value][] = $line->figure();
        }
        $income = Money::sum($byType[AccountType::Income->value]);
        $expenditure = Money::sum($byType[AccountType::Expense->value]);

        return ['income' => $income, 'expenditure' => $expenditure, 'surplus' => AccumulatedSurplus::forYear($income, $expenditure)];
    }
}
