<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Actions\Concerns\HandlesBudgets;
use App\Modules\Ledger\BudgetStatus;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\Budget;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Str;

/**
 * Saves a budget (design 3.13, 7.2; D49; plan G3, M8): new ($budget null, its author the signed-in user) or one still a
 * draft (`form|ledger.budget.not_a_draft` otherwise), for one of the school's financial years
 * (`fiscal_year_id|ledger.budget.year_invalid`), named (`name|ledger.budget.name_required`), its lines rewritten whole.
 * It keeps at least one line (`lines|ledger.budget.no_lines`), each on one of the school's income or expense accounts
 * that takes postings (`lines|ledger.budget.account_invalid`), for the year (`fiscal_period_id` null) or one of the
 * year's months (`lines|ledger.budget.month_invalid`), with an amount that is not nothing
 * (`lines|ledger.budget.amount_zero`; below nothing is a deduction, kept as its size and `is_deduction`). An account
 * takes one line for the year or a line per month, never the same twice (`lines|ledger.budget.line_twice`) and never
 * both (`lines|ledger.budget.yearly_and_monthly`). Its total is the sum of the lines' sizes. Every save records the
 * signed-in user as its last editor and among its editors. ledger.budget.manage. Locks: the budget FOR UPDATE (an edit).
 */
final readonly class SaveBudget
{
    use HandlesBudgets;

    public function __construct(private CurrentSchool $current) {}

    /**
     * @param  list<array{account_id: string, fiscal_period_id: ?string, amount: Money}>  $lines
     */
    public function handle(?Budget $budget, string $fiscalYearId, string $name, array $lines): Budget
    {
        $userId = AccessContext::require(LedgerPermission::BUDGET_MANAGE)->userId;
        $this->current->require();
        $name = FieldInput::requiredText($name, new FieldError('name', 'ledger.budget.name_required'));

        return Transactions::run(function () use ($budget, $fiscalYearId, $name, $lines, $userId): Budget {
            $year = (Str::isUuid($fiscalYearId) ? FiscalYear::query()->find($fiscalYearId) : null)
                ?? throw new FieldError('fiscal_year_id', 'ledger.budget.year_invalid');
            $rows = self::rows($year, $lines);

            if ($budget === null) {
                $locked = new Budget(['status' => BudgetStatus::Draft]);
                $locked->forceFill(['created_by_user_id' => $userId]);
            } else {
                $locked = self::lockBudget($budget);
                if (! $locked->status->isEditable()) {
                    throw new FieldError('form', 'ledger.budget.not_a_draft');
                }
            }

            $locked->forceFill([
                'updated_by_user_id' => $userId,
                'editor_user_ids' => array_values(array_unique([...$locked->makers(), $userId])),
            ])->fill([
                'fiscal_year_id' => $year->id,
                'name' => $name,
                'total_amount' => Money::sum(array_column($rows, 'amount')),
            ])->save();

            $saved = self::writeLines($locked, $rows);
            if ($budget !== null) {
                self::sync($budget, $saved);
            }

            return $saved;
        });
    }

    /**
     * The lines as rows to write, checked.
     *
     * @param  list<array{account_id: string, fiscal_period_id: ?string, amount: Money}>  $lines
     * @return list<array{account_id: string, fiscal_period_id: ?string, amount: Money, is_deduction: bool}>
     */
    private static function rows(FiscalYear $year, array $lines): array
    {
        if ($lines === []) {
            throw new FieldError('lines', 'ledger.budget.no_lines');
        }

        $accounts = LedgerAccount::query()->whereKey(array_values(array_filter(array_column($lines, 'account_id'), Str::isUuid(...))))->get()->keyBy('id');
        $months = FiscalPeriod::query()->where('fiscal_year_id', $year->id)->pluck('id')->all();
        $rows = $seen = $yearly = $monthly = [];
        foreach ($lines as $line) {
            $account = $accounts->get($line['account_id']);
            if (! $account instanceof LedgerAccount || ! in_array($account->type, [AccountType::Income, AccountType::Expense], true) || ! $account->takesPostings()) {
                throw new FieldError('lines', 'ledger.budget.account_invalid');
            }
            $month = $line['fiscal_period_id'];
            if ($month !== null && ! in_array($month, $months, true)) {
                throw new FieldError('lines', 'ledger.budget.month_invalid');
            }
            if ($line['amount']->isZero()) {
                throw new FieldError('lines', 'ledger.budget.amount_zero');
            }
            $key = $account->id.'|'.($month ?? 'year');
            if (isset($seen[$key])) {
                throw new FieldError('lines', 'ledger.budget.line_twice');
            }
            $seen[$key] = true;
            $month === null ? $yearly[$account->id] = true : $monthly[$account->id] = true;
            $rows[] = ['account_id' => $account->id, 'fiscal_period_id' => $month, 'amount' => $line['amount']->abs(), 'is_deduction' => ! $line['amount']->isPositive()];
        }
        if (array_intersect_key($yearly, $monthly) !== []) {
            throw new FieldError('lines', 'ledger.budget.yearly_and_monthly');
        }

        return $rows;
    }
}
