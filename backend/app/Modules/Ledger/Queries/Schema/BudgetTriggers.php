<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries\Schema;

use App\Modules\Ledger\BudgetStatus;
use App\Modules\Ledger\Contracts\AccountType;
use App\Platform\Database\BlueprintMacros;
use App\Platform\Database\Triggers;
use Illuminate\Database\Schema\Grammars\PostgresGrammar;
use Illuminate\Support\Facades\DB;
use LogicException;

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
     * linesSumTo()'s deferred check on budgets (BlueprintMacros::LINES_SUM_SUFFIX), kept under its name so
     * `set constraints budget_lines_sum immediate` and its refusals stay as they were.
     */
    public const string LINES_SUM = 'budget_lines'.BlueprintMacros::LINES_SUM_SUFFIX;

    /** The function the budget's sum check runs on every change (linesSumTo's own runs on inserts only). */
    private const string LINES_SUM_ON_CHANGE = 'budget_lines_sum_on_change';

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

    /**
     * At commit (deferred), after any write to a budget or its lines: the budget keeps at least one line and its total
     * is the sum of its lines' amounts (review I-1). linesSumTo() checks this on inserts only, for insert-only lines and
     * a parent whose total never changes; a draft budget's lines are rewritten and its total moves with them, so here
     * the same check, under the same name, runs on every insert, update and delete of a line (the old budget and the
     * new) and on every insert and update of a budget. A submitted budget's total is then always its lines' sum, and so
     * is the total the principal decides. A budget it cannot see (another school's) is left to RLS.
     */
    public static function linesAddUpOnEveryChange(): void
    {
        $grammar = DB::connection()->getSchemaGrammar();
        if (! $grammar instanceof PostgresGrammar) {
            throw new LogicException('Triggers are written for PostgreSQL.');
        }
        $name = $grammar->wrap(self::LINES_SUM);
        $function = $grammar->wrap(self::LINES_SUM_ON_CHANGE);

        DB::statement(BlueprintMacros::functionFor($grammar, self::LINES_SUM_ON_CHANGE, "declare
                budget_ids uuid[];
                one_budget uuid;
                line_count bigint;
                adds_up boolean;
            begin
                if tg_table_name = 'budgets' then
                    budget_ids := array[new.id];
                elsif tg_op = 'INSERT' then
                    budget_ids := array[new.budget_id];
                elsif tg_op = 'DELETE' then
                    budget_ids := array[old.budget_id];
                else
                    budget_ids := array[new.budget_id, old.budget_id];
                end if;
                foreach one_budget in array budget_ids loop
                    select count(l.id), coalesce(sum(l.amount), 0) = b.total_amount into line_count, adds_up
                        from budgets b left join budget_lines l on l.budget_id = b.id
                        where b.id = one_budget group by b.id, b.total_amount;
                    if not found then
                        continue;
                    end if;
                    if line_count < 1 then
                        ".BlueprintMacros::raiseFor(self::LINES_SUM.'_count: a row of budgets needs at least 1 budget_lines', 'check_violation').'
                    end if;
                    if adds_up is not true then
                        '.BlueprintMacros::raiseFor(self::LINES_SUM.': the amount of the budget_lines of a row of budgets do not each add up to its total_amount', 'check_violation').'
                    end if;
                end loop;
                return null;
            end'));
        DB::statement("drop trigger if exists {$name} on budget_lines");
        DB::statement("drop trigger if exists {$name} on budgets");
        DB::statement("create constraint trigger {$name} after insert or update or delete on budget_lines deferrable initially deferred for each row execute function {$function}()");
        DB::statement("create constraint trigger {$name} after insert or update on budgets deferrable initially deferred for each row execute function {$function}()");
    }

    /** linesAddUpOnEveryChange() undone: linesSumTo()'s own insert-only triggers, on its own function, again. */
    public static function linesAddUpOnInsertOnly(): void
    {
        $name = DB::connection()->getQueryGrammar()->wrap(self::LINES_SUM);

        DB::statement("drop trigger if exists {$name} on budget_lines");
        DB::statement("drop trigger if exists {$name} on budgets");
        DB::statement("create constraint trigger {$name} after insert on budget_lines deferrable initially deferred for each row execute function {$name}('budget_id')");
        DB::statement("create constraint trigger {$name} after insert on budgets deferrable initially deferred for each row execute function {$name}('id')");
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
