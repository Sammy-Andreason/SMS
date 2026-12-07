<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire\Budgets;

use App\Modules\Ledger\BudgetStatus;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\Budget;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\SelectFilter;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/books/budgets` (design 3.13, 7.2; D49; plan G3): every budget with its financial year, total and status (an
 * approved one replaced by a revision says so), with a filter by status; each opens on its own page (editable while a
 * draft, read only after). New opens a blank one. ledger.budget.manage: the accountant's.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    public function mount(): void
    {
        $this->requirePermission(LedgerPermission::BUDGET_MANAGE);
    }

    /** @return Builder<Budget> */
    protected function query(): Builder
    {
        return Budget::query()->with('fiscalYear');
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();

        return [
            Column::make('fiscal_year_id', 'ledger.budget.year')->format(fn (Budget $row): string => $row->fiscalYear->name),
            Column::make('name', 'ledger.budget.name')->sortable()->searchable()
                ->link(fn (Budget $row): string => route('ledger.budgets.edit', ['school' => $school, 'budget' => $row])),
            Column::make('total_amount', 'ledger.budget.total')->format(fn (Budget $row): string => $row->total_amount->format()),
            Column::make('status', 'ledger.budget.status')
                ->format(fn (Budget $row): string => (string) __($row->superseded_at !== null ? 'ledger.budget.status.superseded' : 'ledger.budget.status.'.$row->status->value))
                ->badge(fn (Budget $row): string => match (true) {
                    $row->inForce() => 'good',
                    $row->status === BudgetStatus::Draft, $row->status === BudgetStatus::Submitted => 'warn',
                    default => 'mute',
                }),
        ];
    }

    /** @return array{string, 'asc'|'desc'} */
    protected function defaultSort(): array
    {
        return ['name', 'asc'];
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        $options = [];
        foreach (BudgetStatus::cases() as $status) {
            $options[$status->value] = 'ledger.budget.status.'.$status->value;
        }

        return [
            SelectFilter::make('status', 'ledger.budget.status', fn (): array => $options, fn (Builder $query, string $value) => $query->where('status', $value)),
        ];
    }

    public function render(): View
    {
        $this->requirePermission(LedgerPermission::BUDGET_MANAGE);

        return view('ui::livewire.table-screen', [
            'eyebrow' => 'ledger.books.eyebrow',
            'title' => 'ledger.budget.title',
            'subtitle' => 'ledger.budget.intro',
            'table' => $this->table(),
            'addUrl' => $this->addUrlFor(LedgerPermission::BUDGET_MANAGE, 'ledger.budgets.create'),
            'addLabel' => 'ledger.budget.new',
        ])->title(__('ledger.budget.title'));
    }
}
