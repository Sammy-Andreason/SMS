<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire\Approvals;

use App\Modules\Ledger\Actions\ApproveBudget;
use App\Modules\Ledger\Actions\RejectBudget;
use App\Modules\Ledger\Calculation\AccumulatedSurplus;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\Budget;
use App\Modules\Ledger\Models\BudgetLine;
use App\Modules\Ledger\Queries\BudgetReads;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/books/approvals/budgets` (design 3.13, 6.3; D49; plan G3): the budgets submitted for this user's decision (never one
 * they made; none without ledger.budget.approve): the financial year, the name, the income, expenditure and surplus it
 * plans, the lines' sizes added up (the stored check the decision is bound to), each account's figure for the year as
 * `code name: Nu. x`, the budget it would replace when its year has one in force, who asked and everyone
 * who made it. Approve while its year has none in force, Approve in its place while it has one, and Reject with a
 * reason, through ApproveBudget and RejectBudget, which ask ApprovalGuard again.
 */
#[Layout('ui::layouts.school')]
class Budgets extends Component
{
    use RequiresPermission, WithDataTable;

    /** @var array<string, string>|null user id => display name, of every maker of a waiting budget, read once a request */
    private ?array $makerNames = null;

    /** @return Builder<Budget> */
    protected function query(): Builder
    {
        return BudgetReads::waiting()->with(['lines.account', 'maker', 'fiscalYear.inForceBudget']);
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        return [
            Column::make('fiscal_year_id', 'ledger.budget.year')->format(fn (Budget $row): string => $row->fiscalYear->name),
            Column::make('name', 'ledger.budget.name')->sortable(),
            // What the principal decides on: income, expenditure and what is left (G3 review M-1); the lines' sizes
            // added up is the stored check the decision is bound to, not a budget figure.
            Column::make('income', 'ledger.budget.income')->format(fn (Budget $row): string => self::planned($row)['income']->format()),
            Column::make('expenditure', 'ledger.budget.expenditure')->format(fn (Budget $row): string => self::planned($row)['expenditure']->format()),
            Column::make('surplus', 'ledger.budget.surplus')->format(fn (Budget $row): string => self::planned($row)['surplus']->format()),
            Column::make('total_amount', 'ledger.budget.lines_check')->format(fn (Budget $row): string => $row->total_amount->format()),
            Column::make('lines', 'ledger.budget.lines')->format(fn (Budget $row): string => implode('; ', self::lines($row))),
            Column::make('replaces', 'ledger.budget.in_force')->format(fn (Budget $row): string => ($inForce = $row->fiscalYear->inForceBudget) === null ? '' : (string) __('ledger.budget.replaces', ['name' => $inForce->name])),
            Column::make('maker', 'ledger.manual.asked_by')->format(fn (Budget $row): string => $row->maker->display_name ?? ''),
            Column::make('makers', 'ledger.manual.made_by')->format(fn (Budget $row): string => implode(', ', self::sortedNames(array_map(fn (string $id): string => $this->makerNames()[$id] ?? '', $row->makers())))),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            // Offered while the year has no budget in force; a click from a screen opened before one was approved is
            // still run, and ApproveBudget refuses it in words (G3 review M-4).
            RowAction::make('approve_budget', 'ledger.budget.approve')->permission(LedgerPermission::BUDGET_APPROVE)
                ->confirm('ledger.budget.approve_confirm')
                ->offeredWhen(fn (Budget $row): bool => ! self::yearHasOneInForce($row))
                ->handle(fn (Budget $row) => app(ApproveBudget::class)->handle($row)),
            RowAction::make('replace_budget', 'ledger.budget.replace')->permission(LedgerPermission::BUDGET_APPROVE)
                ->confirm('ledger.budget.replace_confirm')
                ->visible(self::yearHasOneInForce(...))
                ->handle(fn (Budget $row) => app(ApproveBudget::class)->handle($row, replace: true)),
            RowAction::make('reject_budget', 'ledger.budget.reject')->permission(LedgerPermission::BUDGET_APPROVE)
                ->confirm('ledger.budget.reject_confirm', reason: true)->tone('danger')
                ->handle(fn (Budget $row, ?string $reason) => app(RejectBudget::class)->handle($row, $reason)),
        ];
    }

    /** @return array{string, 'asc'|'desc'} */
    protected function defaultSort(): array
    {
        return ['name', 'asc'];
    }

    /** Whether $row's year has a budget in force, so approving $row replaces it (loaded with the row). */
    private static function yearHasOneInForce(Budget $row): bool
    {
        return $row->fiscalYear->inForceBudget !== null;
    }

    /**
     * What $row plans: its income lines added up (a deduction, such as fee concessions, below nothing), its expenditure
     * lines added up, and the surplus, income less expenditure.
     *
     * @return array{income: Money, expenditure: Money, surplus: Money}
     */
    private static function planned(Budget $row): array
    {
        $byType = [AccountType::Income->value => [], AccountType::Expense->value => []];
        foreach ($row->lines as $line) {
            $byType[$line->account->type->value][] = $line->figure();
        }
        $income = Money::sum($byType[AccountType::Income->value]);
        $expenditure = Money::sum($byType[AccountType::Expense->value]);

        return ['income' => $income, 'expenditure' => $expenditure, 'surplus' => AccumulatedSurplus::forYear($income, $expenditure)];
    }

    /**
     * The display names of every maker of the budgets waiting, in one read for the page.
     *
     * @return array<string, string>
     */
    private function makerNames(): array
    {
        if ($this->makerNames === null) {
            $ids = [];
            foreach (BudgetReads::waiting()->get() as $budget) {
                array_push($ids, ...$budget->makers());
            }
            $this->makerNames = User::query()->whereKey(array_values(array_unique($ids)))->get(['id', 'display_name'])
                ->mapWithKeys(fn (User $user): array => [$user->id => (string) $user->display_name])->all();
        }

        return $this->makerNames;
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private static function sortedNames(array $names): array
    {
        $names = array_values(array_filter($names, fn (string $name): bool => $name !== ''));
        sort($names);

        return $names;
    }

    /**
     * Each account of $row with its figure for the year (its lines summed; a deduction below nothing), by code.
     *
     * @return list<string>
     */
    private static function lines(Budget $row): array
    {
        $byAccount = [];
        foreach ($row->lines->sortBy(fn (BudgetLine $line): string => $line->account->code) as $line) {
            $byAccount[$line->account->label()][] = $line->figure();
        }

        return array_map(fn (string $account, array $figures): string => (string) __('ledger.budget.line', ['account' => $account, 'amount' => Money::sum($figures)->format()]), array_keys($byAccount), array_values($byAccount));
    }

    public function render(): View
    {
        return view('ui::livewire.table-screen', [
            'eyebrow' => 'ledger.books.eyebrow',
            'title' => 'ledger.budget.approvals.title',
            'subtitle' => 'ledger.budget.approvals.intro',
            'table' => $this->table(),
        ])->title(__('ledger.budget.approvals.title'));
    }
}
