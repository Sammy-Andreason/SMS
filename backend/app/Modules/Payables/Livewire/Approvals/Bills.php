<?php

declare(strict_types=1);

namespace App\Modules\Payables\Livewire\Approvals;

use App\Modules\Payables\Actions\ApproveBill;
use App\Modules\Payables\Actions\ConfirmOpeningBill;
use App\Modules\Payables\Actions\RejectBill;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillLine;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Queries\BillApprovals;
use App\Modules\Payables\Support\SupplierAccounts;
use App\Platform\Ui\Forms\OpensFiles;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/payables/approvals` (design 6.3, 7.2; D40; plan E2a): the bills above the school's approval limit waiting for this
 * user's decision (payables.bill.approve; never one they submitted, D34): the supplier, their number, the bill date,
 * what it is for, its lines as `code name: amount (what for)`, the total and who asked; each with its photo (a link
 * signed when it is opened), Approve, and Reject with a reason, through ApproveBill and RejectBill, which ask
 * ApprovalGuard again; and the opening bills above the limit waiting to be confirmed (review I1), each with Confirm
 * (ConfirmOpeningBill). The principal holds no payables.bill.manage, so the bill is shown here in full. As the other
 * approvals screens: the route holds payables.bill.approve, each row action asks it again, and the list is empty
 * without it.
 */
#[Layout('ui::layouts.school')]
class Bills extends Component
{
    use OpensFiles, RequiresPermission, WithDataTable;

    /** @var array<string, string>|null the accounts the lines shown name, archived ones too, by id, read as rows need them */
    private ?array $accounts = null;

    /** @return Builder<Bill> */
    protected function query(): Builder
    {
        return BillApprovals::waiting()->with(['supplier', 'lines', 'maker', 'author']);
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        return [
            Column::date('bill_date', 'payables.bill.date')->sortable(),
            Column::make('supplier_id', 'payables.bill.supplier')->format(fn (Bill $row): string => $row->supplier->name),
            Column::make('supplier_bill_no', 'payables.bill.number')->format(fn (Bill $row): string => $row->supplier_bill_no ?? ''),
            Column::make('description', 'payables.bill.description'),
            Column::make('lines', 'payables.bill.lines')->format(fn (Bill $row): string => implode('; ', $this->lines($row))),
            Column::make('total_amount', 'payables.bill.total')->format(fn (Bill $row): string => $row->total_amount->format()),
            // An opening bill waiting to be confirmed was recorded, not submitted: its row says so (re-review m8).
            Column::make('maker', 'payables.bill.asked_by')->format(fn (Bill $row): string => $row->is_opening
                ? (string) __('payables.bill.recorded_by_name', ['name' => $row->author->display_name ?? ''])
                : ($row->maker->display_name ?? '')),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('photo_bill', 'payables.bill.open_photo')->permission(PayablesPermission::BILL_APPROVE)
                ->visible(fn (Bill $row): bool => $row->photo_file_id !== null)
                ->handle(fn (Bill $row) => $this->openFileInTab($row->photo()->firstOrFail())),
            RowAction::make('approve_bill', 'payables.approvals.approve')->permission(PayablesPermission::BILL_APPROVE)
                ->visible(fn (Bill $row): bool => ! $row->is_opening)
                ->confirm('payables.approvals.approve_confirm')
                ->handle(fn (Bill $row) => app(ApproveBill::class)->handle($row))->done('ui.table.approved'),
            RowAction::make('reject_bill', 'payables.approvals.reject')->permission(PayablesPermission::BILL_APPROVE)
                ->visible(fn (Bill $row): bool => ! $row->is_opening)
                ->confirm('payables.approvals.reject_confirm', reason: true)->tone('danger')
                ->handle(fn (Bill $row, ?string $reason) => app(RejectBill::class)->handle($row, $reason))->done('ui.table.rejected'),
            // An opening bill above the limit (review I1): confirmed, not decided; it is voided from its own page.
            RowAction::make('confirm_opening_bill', 'payables.approvals.confirm')->permission(PayablesPermission::BILL_APPROVE)
                ->visible(fn (Bill $row): bool => $row->is_opening)
                ->confirm('payables.approvals.confirm_opening')
                ->handle(fn (Bill $row) => app(ConfirmOpeningBill::class)->handle($row))->done('payables.approvals.confirmed_done'),
        ];
    }

    /** With nothing searched or filtered: the inbox is empty (live test M9). */
    protected function emptyKey(): string
    {
        return 'ui.table.nothing_waiting';
    }

    /** @return array{string, 'asc'|'desc'} */
    protected function defaultSort(): array
    {
        return ['bill_date', 'asc'];
    }

    /**
     * Each line of $row as the approver reads it: its account, amount and what it was for.
     *
     * @return list<string>
     */
    private function lines(Bill $row): array
    {
        $ids = array_values($row->lines->map(fn (BillLine $line): string => $line->expense_account_id)->all());
        $missing = array_values(array_diff($ids, array_keys($this->accounts ?? [])));
        $this->accounts = ($this->accounts ?? []) + ($missing === [] ? [] : app(SupplierAccounts::class)->labels($missing));

        return array_values($row->lines->map(fn (BillLine $line): string => (string) __('payables.approvals.line', [
            'account' => $this->accounts[$line->expense_account_id] ?? '',
            'amount' => $line->amount->format(),
            'description' => $line->description,
        ]))->all());
    }

    public function render(): View
    {
        return view('ui::livewire.table-screen', [
            'eyebrow' => 'payables.eyebrow',
            'title' => 'payables.approvals.title',
            'subtitle' => 'payables.approvals.intro',
            'table' => $this->table(),
        ])->title(__('payables.approvals.title'));
    }
}
