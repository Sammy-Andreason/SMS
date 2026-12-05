<?php

declare(strict_types=1);

namespace App\Modules\Payables\Livewire\Suppliers;

use App\Modules\Payables\Actions\ArchiveSupplier;
use App\Modules\Payables\Actions\RestoreSupplier;
use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Queries\BillReads;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\SelectFilter;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/payables/suppliers`: the school's suppliers (design 3.9, 7.2), with what the school owes each on its approved bills
 * (E2a), and Archive and Restore (payables.supplier.manage).
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    /** @var array<string, Money>|null what each supplier is owed, read once a request */
    private ?array $owed = null;

    /** @return Builder<Supplier> */
    protected function query(): Builder
    {
        return Supplier::query();
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();

        return [
            Column::make('name', 'payables.suppliers.name')->sortable()->searchable('tax_no')
                ->link(fn (Supplier $row): string => route('payables.suppliers.edit', ['school' => $school, 'supplier' => $row])),
            Column::make('phone', 'payables.suppliers.phone')->format(fn (Supplier $row): string => $row->phone ?? ''),
            // Only the end of the bank account number: the number itself is never shown.
            Column::make('account_no_last4', 'payables.suppliers.bank_account')
                ->format(fn (Supplier $row): string => $row->account_no_last4 === null ? '' : trim(($row->bank_name ?? '').' '.__('payables.suppliers.ending', ['last4' => $row->account_no_last4]))),
            Column::make('payment_terms_days', 'payables.suppliers.terms_column')->sortable()
                ->format(fn (Supplier $row): string => (string) trans_choice('payables.suppliers.terms_days', $row->payment_terms_days, ['days' => $row->payment_terms_days])),
            Column::make('owed', 'payables.suppliers.owed')->format(fn (Supplier $row): string => (($this->owed ??= BillReads::owedBySupplier())[$row->id] ?? null)?->format() ?? ''),
            Column::archivedStatus('payables.suppliers.status.label', 'payables.suppliers.status.active', 'payables.suppliers.status.archived'),
        ];
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        return [
            SelectFilter::archived('payables.suppliers.status.label', 'payables.suppliers.status.active', 'payables.suppliers.status.archived'),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return RowAction::archivePair(
            PayablesPermission::SUPPLIER,
            'payables.suppliers',
            fn (Supplier $row, ?string $reason) => app(ArchiveSupplier::class)->handle($row, $reason),
            fn (Supplier $row, ?string $reason) => app(RestoreSupplier::class)->handle($row, $reason),
        );
    }

    public function render(): View
    {
        return view('payables::livewire.suppliers.index', [
            'table' => $this->table(),
            'addUrl' => $this->addUrlFor(PayablesPermission::SUPPLIER, 'payables.suppliers.create'),
        ])->title(__('payables.suppliers.title'));
    }
}
