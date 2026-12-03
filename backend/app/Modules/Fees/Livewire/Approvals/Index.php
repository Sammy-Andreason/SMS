<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\Approvals;

use App\Modules\Fees\Actions\ApproveConcession;
use App\Modules\Fees\Actions\RejectConcession;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Queries\FeeApprovals;
use App\Modules\Fees\Support\ConcessionLabel;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/fees/approvals` (plan N5): the fee documents waiting for this user's decision, which FeeApprovals lists (those
 * of a type whose approve permission they hold, never their own, D34), each with Approve and Reject (with a reason)
 * through its Actions, which ask ApprovalGuard again. Concessions now; C10a and C10b add their documents.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    /** @return Builder<FeeConcession> */
    protected function query(): Builder
    {
        return FeeApprovals::concessions();
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        return [
            Column::make('student', 'fees.approvals.student')
                ->format(fn (FeeConcession $row): string => $row->feeEnrolment->enrolment->student->fullName()),
            Column::make('concession', 'fees.approvals.what')->format(fn (FeeConcession $row): string => ConcessionLabel::of($row)),
            Column::make('from_month', 'fees.concessions.months')->sortable()->format(fn (FeeConcession $row): string => ConcessionLabel::months($row)),
            Column::make('reason', 'fees.concessions.reason'),
            Column::make('maker', 'fees.approvals.proposed_by')->format(fn (FeeConcession $row): string => $row->maker->display_name),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('approve', 'fees.approvals.approve')->permission(FeesPermission::CONCESSION_APPROVE)->confirm('fees.approvals.approve_confirm')
                ->handle(fn (FeeConcession $row) => app(ApproveConcession::class)->handle($row)),
            RowAction::make('reject', 'fees.approvals.reject')->permission(FeesPermission::CONCESSION_APPROVE)->confirm('fees.approvals.reject_confirm', reason: true)->tone('danger')
                ->handle(fn (FeeConcession $row, ?string $reason) => app(RejectConcession::class)->handle($row, $reason)),
        ];
    }

    public function render(): View
    {
        return view('ui::livewire.table-screen', [
            'eyebrow' => 'fees.setup.eyebrow',
            'title' => 'fees.approvals.title',
            'subtitle' => 'fees.approvals.intro',
            'table' => $this->table(),
        ])->title(__('fees.approvals.title'));
    }
}
