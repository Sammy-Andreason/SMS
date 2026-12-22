<?php

declare(strict_types=1);

namespace App\Modules\Payables\Livewire\Bills;

use App\Modules\Payables\BillApprovalTier;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Queries\BillApprovals;
use App\Modules\Payables\Queries\BillReads;
use App\Modules\Payables\Queries\HighApprovers;
use App\Modules\Payables\Queries\SupplierOptions;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\SelectFilter;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/payables/bills` (design 7.2; plan E2a): the school's supplier bills, by status, supplier and due date (overdue, or
 * due within a fortnight), with what each approved one still owes; each opens on its own page. New opens a blank one.
 * A bill waiting above the principal's limit reads "Waiting for a director", and while one waits and nobody live may
 * approve it (HighApprovers) the list says so (pilot plan B1.3). payables.bill.manage: the accountant's.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    /** "Due soon": approved and due within this many days. */
    private const int DUE_SOON_DAYS = 14;

    public function mount(): void
    {
        $this->requirePermission(PayablesPermission::BILL_MANAGE);
    }

    /** @return Builder<Bill> */
    protected function query(): Builder
    {
        return BillReads::withPaid(Bill::query()->with('supplier'));
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();

        return [
            Column::date('bill_date', 'payables.bill.date')->sortable(),
            Column::make('supplier_id', 'payables.bill.supplier')->format(fn (Bill $row): string => $row->supplier->name),
            Column::make('supplier_bill_no', 'payables.bill.number')->searchable('description')->format(fn (Bill $row): string => $row->supplier_bill_no ?? ''),
            Column::make('description', 'payables.bill.description')
                ->link(fn (Bill $row): string => route('payables.bills.show', ['school' => $school, 'bill' => $row])),
            Column::date('due_on', 'payables.bill.due_on')->sortable(),
            Column::make('total_amount', 'payables.bill.total')->format(fn (Bill $row): string => $row->total_amount->format()),
            Column::make('owed', 'payables.bill.owed')->format(fn (Bill $row): string => BillReads::owedOn($row)?->format() ?? ''),
            Column::make('status', 'payables.bill.status')
                ->format(fn (Bill $row): string => (string) __($row->status === BillStatus::Submitted && $row->approval_tier === BillApprovalTier::High
                    ? 'payables.bill.status.waiting_high' : 'payables.bill.status.'.$row->status->value))
                ->badge(fn (Bill $row): string => match ($row->status) {
                    BillStatus::Approved => 'good',
                    BillStatus::Draft, BillStatus::Submitted => 'warn',
                    BillStatus::Rejected, BillStatus::Void => 'mute',
                }),
        ];
    }

    /** @return array{string, 'asc'|'desc'} */
    protected function defaultSort(): array
    {
        return ['bill_date', 'desc'];
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        $statuses = [];
        foreach (BillStatus::cases() as $status) {
            $statuses[$status->value] = 'payables.bill.status.'.$status->value;
        }
        $today = app(SchoolClock::class)->today();

        return [
            SelectFilter::make('status', 'payables.bill.status', fn (): array => $statuses, fn (Builder $query, string $value) => $query->where('status', $value)),
            SelectFilter::make('supplier', 'payables.bill.supplier', fn (): array => app(SupplierOptions::class)->all(), fn (Builder $query, string $value) => $query->where('supplier_id', $value))->literalLabels(),
            SelectFilter::make('due', 'payables.bill.due_on', fn (): array => ['overdue' => 'payables.bill.due.overdue', 'soon' => 'payables.bill.due.soon'], fn (Builder $query, string $value) => $query
                ->where('status', BillStatus::Approved)
                ->when($value === 'overdue', fn (Builder $due) => $due->where('due_on', '<', $today->toDateString()))
                ->when($value === 'soon', fn (Builder $due) => $due->whereBetween('due_on', [$today->toDateString(), $today->addDays(self::DUE_SOON_DAYS)->toDateString()]))),
        ];
    }

    public function render(): View
    {
        $this->requirePermission(PayablesPermission::BILL_MANAGE);

        return view('ui::livewire.table-screen', [
            'eyebrow' => 'payables.eyebrow',
            'title' => 'payables.bills.title',
            'subtitle' => 'payables.bills.intro',
            'table' => $this->table(),
            'notice' => BillApprovals::highWaiting() && ! app(HighApprovers::class)->exist() ? 'payables.bills.no_high_approver' : null,
            'addUrl' => $this->addUrlFor(PayablesPermission::BILL_MANAGE, 'payables.bills.create'),
            'addLabel' => 'payables.bills.new',
        ])->title(__('payables.bills.title'));
    }
}
