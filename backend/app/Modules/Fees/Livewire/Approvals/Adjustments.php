<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\Approvals;

use App\Modules\Fees\Actions\ApproveAdjustmentRequest;
use App\Modules\Fees\Actions\RejectAdjustmentRequest;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Queries\FeeApprovals;
use App\Modules\Fees\Support\MonthLabels;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/fees/approvals/adjustments` (plan N5, C10a): the requests to cancel or write off a charge waiting for this user's
 * decision, which FeeApprovals lists (of a kind whose approve permission they hold, never their own, D34): the
 * student, the charge, what is asked (a cancellation of an amount or of the months from one, or a write-off), the
 * reason and who asked; each with Approve and Reject (with a reason) through ApproveAdjustmentRequest and
 * RejectAdjustmentRequest, which ask ApprovalGuard again.
 */
#[Layout('ui::layouts.school')]
class Adjustments extends Component
{
    use RequiresPermission, WithDataTable;

    /** @return Builder<FeeAdjustmentRequest> */
    protected function query(): Builder
    {
        return FeeApprovals::adjustmentRequests()->with(['charge.enrolment.student', 'charge.head', 'maker']);
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        return [
            Column::make('student', 'fees.approvals.student')->format(fn (FeeAdjustmentRequest $row): string => $row->charge->enrolment->student->fullName()),
            Column::make('charge', 'fees.approvals.charge')->format(fn (FeeAdjustmentRequest $row): string => $row->charge->description),
            Column::make('asked', 'fees.approvals.asked')->format(fn (FeeAdjustmentRequest $row): string => self::asked($row)),
            Column::make('reason', 'fees.approvals.reason'),
            Column::make('maker', 'fees.approvals.asked_by')->format(fn (FeeAdjustmentRequest $row): string => $row->maker->display_name),
        ];
    }

    /**
     * Approve and Reject, under the route's fees.cancellation.approve: a write-off is fees.writeoff.approve's, which a
     * guard rail holds is granted to exactly the same roles (FeesPermission::APPROVE), and the Actions ask
     * ApprovalGuard for each request's own permission again.
     *
     * @return list<RowAction>
     */
    protected function rowActions(): array
    {
        return [
            RowAction::make('approve_request', 'fees.approvals.approve')->permission(FeesPermission::CANCELLATION_APPROVE)
                ->confirm('fees.approvals.approve_request_confirm')->warning(fn (FeeAdjustmentRequest $row): string => (string) __($row->kind === AdjustmentKind::WriteOff ? 'fees.approvals.write_off_warning' : 'fees.approvals.cancellation_warning'))
                ->handle(fn (FeeAdjustmentRequest $row) => app(ApproveAdjustmentRequest::class)->handle($row))->done('ui.table.approved'),
            RowAction::make('reject_request', 'fees.approvals.reject')->permission(FeesPermission::CANCELLATION_APPROVE)
                ->confirm('fees.approvals.reject_request_confirm', reason: true)->tone('danger')
                ->handle(fn (FeeAdjustmentRequest $row, ?string $reason) => app(RejectAdjustmentRequest::class)->handle($row, $reason))->done('ui.table.rejected'),
        ];
    }

    /** "Cancel Nu. 28,000.00 (from July 2026)" or "Write off Nu. 14,000.00". */
    private static function asked(FeeAdjustmentRequest $row): string
    {
        return match (true) {
            $row->kind === AdjustmentKind::WriteOff => (string) __('fees.approvals.asked_write_off', ['amount' => $row->amount->format()]),
            $row->months_from !== null => (string) __('fees.approvals.asked_cancel_from', ['amount' => $row->amount->format(), 'month' => MonthLabels::month($row->months_from)]),
            default => (string) __('fees.approvals.asked_cancel', ['amount' => $row->amount->format()]),
        };
    }

    public function render(): View
    {
        return view('fees::livewire.approvals', ['tab' => 'adjustments', 'table' => $this->table()])->title(__('fees.approvals.title'));
    }
}
