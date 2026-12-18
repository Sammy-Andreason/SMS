<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\Approvals;

use App\Modules\Fees\Actions\ApproveRefund;
use App\Modules\Fees\Actions\RejectRefund;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Queries\FeeApprovals;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/fees/approvals/refunds` (plan N5, C10b): the refunds of advance waiting for this user's decision, which
 * FeeApprovals lists (with fees.refund.approve, never their own, D34): the student, the payment it is refunded from,
 * the amount, the reason and who asked; each with Approve and Reject (with a reason) through ApproveRefund and
 * RejectRefund, which ask ApprovalGuard again. A kit table with the kit's own row-action dialogs, as the other two
 * tabs are (the kit table owns the `reason` its dialog binds, so AsksToConfirm is for the screens that are no kit
 * table: the Refunds screen and the student page).
 */
#[Layout('ui::layouts.school')]
class Refunds extends Component
{
    use RequiresPermission, WithDataTable;

    /** @return Builder<FeeRefund> */
    protected function query(): Builder
    {
        return FeeApprovals::refunds()->with(['student', 'line.payment', 'maker']);
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        return [
            Column::make('student', 'fees.approvals.student')->format(fn (FeeRefund $row): string => $row->student->fullName()),
            Column::make('receipt', 'fees.refunds.receipt')->format(fn (FeeRefund $row): string => $row->line->payment->receipt_no),
            Column::make('amount', 'fees.refunds.amount')->format(fn (FeeRefund $row): string => $row->amount->format()),
            Column::make('reason', 'fees.approvals.reason'),
            Column::make('maker', 'fees.approvals.asked_by')->format(fn (FeeRefund $row): string => $row->maker->display_name),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('approve_refund', 'fees.approvals.approve')->permission(FeesPermission::REFUND_APPROVE)
                ->confirm('fees.approvals.approve_refund_confirm')->warning(fn (FeeRefund $row): string => (string) __('fees.approvals.refund_warning'))
                ->handle(fn (FeeRefund $row) => app(ApproveRefund::class)->handle($row))->done('ui.table.approved'),
            RowAction::make('reject_refund', 'fees.approvals.reject')->permission(FeesPermission::REFUND_APPROVE)
                ->confirm('fees.approvals.reject_refund_confirm', reason: true)->tone('danger')
                ->handle(fn (FeeRefund $row, ?string $reason) => app(RejectRefund::class)->handle($row, $reason))->done('ui.table.rejected'),
        ];
    }

    public function render(): View
    {
        return view('fees::livewire.approvals', ['tab' => 'refunds', 'table' => $this->table()])->title(__('fees.approvals.title'));
    }
}
