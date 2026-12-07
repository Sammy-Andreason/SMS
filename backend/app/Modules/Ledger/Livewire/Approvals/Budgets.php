<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire\Approvals;

use App\Modules\Ledger\Actions\ApproveBudget;
use App\Modules\Ledger\Actions\RejectBudget;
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
 * they made; none without ledger.budget.approve): the financial year, the name, the total, each account's figure for
 * the year as `code name: Nu. x`, the budget it would replace when its year has one in force, who asked and everyone
 * who made it. Approve while its year has none in force, Approve in its place while it has one, and Reject with a
 * reason, through ApproveBudget and RejectBudget, which ask ApprovalGuard again.
 */
#[Layout('ui::layouts.school')]
class Budgets extends Component
{
    use RequiresPermission, WithDataTable;

    /** @return Builder<Budget> */
    protected function query(): Builder
    {
        return BudgetReads::waiting()->with(['lines.account', 'maker', 'fiscalYear']);
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        return [
            Column::make('fiscal_year_id', 'ledger.budget.year')->format(fn (Budget $row): string => $row->fiscalYear->name),
            Column::make('name', 'ledger.budget.name')->sortable(),
            Column::make('total_amount', 'ledger.budget.total')->format(fn (Budget $row): string => $row->total_amount->format()),
            Column::make('lines', 'ledger.budget.lines')->format(fn (Budget $row): string => implode('; ', self::lines($row))),
            Column::make('replaces', 'ledger.budget.in_force')->format(fn (Budget $row): string => ($inForce = BudgetReads::approved($row->fiscalYear)) === null ? '' : (string) __('ledger.budget.replaces', ['name' => $inForce->name])),
            Column::make('maker', 'ledger.manual.asked_by')->format(fn (Budget $row): string => $row->maker->display_name ?? ''),
            Column::make('makers', 'ledger.manual.made_by')->format(fn (Budget $row): string => implode(', ', User::query()->whereKey($row->makers())->orderBy('display_name')->get()->map(fn (User $user): string => $user->display_name)->all())),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('approve_budget', 'ledger.budget.approve')->permission(LedgerPermission::BUDGET_APPROVE)
                ->confirm('ledger.budget.approve_confirm')
                ->visible(fn (Budget $row): bool => ! self::yearHasOneInForce($row))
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

    /** Whether $row's year has a budget in force, so approving $row replaces it. */
    private static function yearHasOneInForce(Budget $row): bool
    {
        return BudgetReads::approved($row->fiscalYear) !== null;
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
