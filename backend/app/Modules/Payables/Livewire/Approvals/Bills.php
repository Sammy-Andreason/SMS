<?php

declare(strict_types=1);

namespace App\Modules\Payables\Livewire\Approvals;

use App\Modules\Payables\Actions\ApproveBill;
use App\Modules\Payables\Actions\ConfirmOpeningBill;
use App\Modules\Payables\Actions\RejectBill;
use App\Modules\Payables\BillApprovalTier;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillLine;
use App\Modules\Payables\Queries\BillApprovals;
use App\Modules\Payables\Support\BillPostingDay;
use App\Modules\Payables\Support\SupplierAccounts;
use App\Platform\Ui\Forms\OpensFiles;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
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
 *
 * `/payables/approvals/high` (pilot plan B1.3; spec 3.4) is the same page for the bills above the principal's limit,
 * told its tier by the route's default: there the route, the list and every row action are
 * payables.bill.approve_high's, the director's. Each page lists its own tier only, so a user who may decide both sees
 * each bill once.
 */
#[Layout('ui::layouts.school')]
class Bills extends Component
{
    use OpensFiles, RequiresPermission, WithDataTable;

    /** The tier this page lists and decides (BillApprovalTier's value): from the route's default, kept across requests. */
    #[Locked]
    public string $tier = 'standard';

    /** @var array<string, string>|null the accounts the lines shown name, archived ones too, by id, read as rows need them */
    private ?array $accounts = null;

    public function mount(string $tier = 'standard'): void
    {
        $this->tier = (BillApprovalTier::tryFrom($tier) ?? abort(404))->value;
    }

    private function approvalTier(): BillApprovalTier
    {
        return BillApprovalTier::from($this->tier);
    }

    /** The permission that decides this page's tier: its route's, its list's and each row action's. */
    private function permission(): string
    {
        return $this->approvalTier()->permission();
    }

    /** @return Builder<Bill> */
    protected function query(): Builder
    {
        return BillApprovals::waiting($this->approvalTier())->with(['supplier', 'lines', 'maker', 'author']);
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
            RowAction::make('photo_bill', 'payables.bill.open_photo')->permission($this->permission())
                ->visible(fn (Bill $row): bool => $row->photo_file_id !== null)
                ->handle(fn (Bill $row) => $this->openFileInTab($row->photo()->firstOrFail())),
            RowAction::make('approve_bill', 'payables.approvals.approve')->permission($this->permission())
                ->visible(fn (Bill $row): bool => ! $row->is_opening)
                ->confirm('payables.approvals.approve_confirm')
                // The bill's month closed since: it is posted on today's date, said before the decision (walk 2, Major 5).
                ->warning(fn (Bill $row): ?string => app(BillPostingDay::class)->notice($row->bill_date))
                ->handle(fn (Bill $row) => app(ApproveBill::class)->handle($row))->done('ui.table.approved'),
            RowAction::make('reject_bill', 'payables.approvals.reject')->permission($this->permission())
                ->visible(fn (Bill $row): bool => ! $row->is_opening)
                ->confirm('payables.approvals.reject_confirm', reason: true)->tone('danger')
                ->handle(fn (Bill $row, ?string $reason) => app(RejectBill::class)->handle($row, $reason))->done('ui.table.rejected'),
            // An opening bill above the limit (review I1): confirmed, not decided; it is voided from its own page.
            RowAction::make('confirm_opening_bill', 'payables.approvals.confirm')->permission($this->permission())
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
        $high = $this->approvalTier() === BillApprovalTier::High;
        $title = $high ? 'payables.nav.approvals_high' : 'payables.approvals.title';

        return view('ui::livewire.table-screen', [
            'eyebrow' => 'payables.eyebrow',
            'title' => $title,
            'subtitle' => $high ? 'payables.approvals.intro_high' : 'payables.approvals.intro',
            'table' => $this->table(),
        ])->title(__($title));
    }
}
