<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries\Schema;

use App\Modules\Ledger\BudgetStatus;
use App\Modules\Ledger\Contracts\AccountType;
use App\Platform\Database\BlueprintMacros;
use App\Platform\Database\Triggers;

/**
 * The triggers of budgets (plan G3, M8), installed by their migration through Platform\Database\Triggers.
 */
final class BudgetTriggers
{
    /** The guard of a budget's lines, and the name its refusal carries. */
    public const string LINES = 'budget_lines_draft';

    /** The guard of a budget's editors, and the name its refusal carries. */
    public const string EDITORS = 'budgets_editors';

    /** The guard of one account's lines, and the name its refusal carries. */
    public const string YEARLY_OR_MONTHLY = 'budget_lines_yearly_or_monthly';

    /** The guard of a line's account, and the name its refusal carries. */
    public const string INCOME_OR_EXPENSE = 'budget_lines_income_or_expense';

    /**
     * Before a budget's line is written, changed or removed: its budget (the old row's and the new row's) is still a
     * `draft`. SaveBudget rewrites the lines of a draft only; once it is submitted, decided or superseded they stay as
     * they were (the budget row itself is held by its freeze and decision triggers). The budget is read as the writer
     * reads it (under RLS) and held FOR SHARE, so a submit (FOR UPDATE on the budget) and a rewrite cannot cross. A
     * budget it cannot see (another school's) lets the row through to the foreign key and RLS.
     */
    public static function linesOfDraft(): void
    {
        Triggers::install('budget_lines', self::LINES, 'before insert or update or delete', "declare
                budget_status text;
            begin
                if tg_op <> 'INSERT' then
                    ".self::draftCheck('old')."
                end if;
                if tg_op <> 'DELETE' then
                    ".self::draftCheck('new')."
                end if;
                return case when tg_op = 'DELETE' then old else new end;
            end");
    }

    /**
     * Before a budget changes: its editors (`editor_user_ids`, every user who saved it) only grow, and not at all once it
     * is no longer a draft, so nobody drops out of its makers (Budget::makers(); as journal drafts' and bills' editors).
     */
    public static function editorsGuard(): void
    {
        $draft = BudgetStatus::Draft->value;

        Triggers::install('budgets', self::EDITORS, 'before update', 'begin
                '.Triggers::checks([[
            "not (new.editor_user_ids @> old.editor_user_ids) or (old.status is distinct from '{$draft}' and new.editor_user_ids is distinct from old.editor_user_ids)",
            self::EDITORS.': a budget keeps every editor, and gains none once it is no longer a draft',
        ]]).'
                return new;
            end');
    }

    /**
     * Before a line is written or changed: an account of a budget has one yearly line (no month) or lines by month,
     * never both (D49; SaveBudget refuses first, `lines|ledger.budget.yearly_and_monthly`). The same account twice for
     * the year, or twice for a month, is the unique indexes' to refuse.
     */
    public static function yearlyOrMonthly(): void
    {
        Triggers::install('budget_lines', self::YEARLY_OR_MONTHLY, 'before insert or update', 'begin
                '.Triggers::checks([[
            'exists (select 1 from budget_lines l where l.school_id = new.school_id and l.budget_id = new.budget_id and l.account_id = new.account_id
                    and l.id is distinct from new.id and (l.fiscal_period_id is null) <> (new.fiscal_period_id is null))',
            self::YEARLY_OR_MONTHLY.': an account takes one yearly line or lines by month, not both',
        ]]).'
                return new;
            end');
    }

    /**
     * Before a line is written or changed: its account is an income or an expense account (a budget is of income and
     * expenditure; SaveBudget refuses first, `lines|ledger.budget.account_invalid`). An account it cannot see is left to
     * the foreign key and RLS.
     */
    public static function incomeOrExpense(): void
    {
        $types = implode(', ', array_map(fn (AccountType $type): string => BlueprintMacros::sqlLiteral($type->value), [AccountType::Income, AccountType::Expense]));

        Triggers::install('budget_lines', self::INCOME_OR_EXPENSE, 'before insert or update', 'declare
                account_type text;
            begin
                select a.type into account_type from ledger_accounts a where a.id = new.account_id and a.school_id = new.school_id;
                if not found then
                    return new;
                end if;
                '.Triggers::checks([[
            "account_type not in ({$types})",
            self::INCOME_OR_EXPENSE.': a budget line is on an income or an expense account',
        ]]).'
                return new;
            end');
    }

    /** The check of one line row ($row: `old` or `new`): its budget, if this school's, is still a draft. */
    private static function draftCheck(string $row): string
    {
        $draft = BudgetStatus::Draft->value;

        return "select b.status into budget_status from budgets b where b.id = {$row}.budget_id and b.school_id = {$row}.school_id for share;
                    if found and budget_status is distinct from '{$draft}' then
                        ".BlueprintMacros::raiseFor(self::LINES.': a line changes only while its budget is a draft', 'check_violation').'
                    end if;';
    }
}
