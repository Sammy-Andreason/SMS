<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\Refunds;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/fees/refunds/write-offs` (design 7.1, C10b): the write-off requests tab of Refunds and write-offs
 * (fees.refund.request). A kit table, newest first, paged: the student, the charge, the amount, the reason, who
 * asked, and where it stands. Asked on the student page; decided on the approvals screen. Nothing to do here.
 */
#[Layout('ui::layouts.school')]
class WriteOffs extends Component
{
    use RequiresPermission, WithDataTable;

    public function mount(): void
    {
        $this->requirePermission(FeesPermission::REFUND_REQUEST);
    }

    /** @return Builder<FeeAdjustmentRequest> */
    protected function query(): Builder
    {
        return FeeAdjustmentRequest::query()->where('kind', AdjustmentKind::WriteOff)->with(['charge.enrolment.student', 'maker']);
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        return [
            Column::make('student', 'fees.refunds.student')->format(fn (FeeAdjustmentRequest $row): string => $row->charge->enrolment->student->fullName()),
            Column::make('charge', 'fees.refunds.charge')->format(fn (FeeAdjustmentRequest $row): string => $row->charge->description),
            Column::make('amount', 'fees.refunds.amount')->format(fn (FeeAdjustmentRequest $row): string => $row->amount->format()),
            Column::make('reason', 'fees.refunds.reason'),
            Column::make('maker', 'fees.refunds.asked_by')->format(fn (FeeAdjustmentRequest $row): string => $row->maker->display_name),
            Column::make('status', 'fees.refunds.status_label')->format(fn (FeeAdjustmentRequest $row): string => (string) __('fees.refunds.writeoff_status.'.$row->status->value))
                ->badge(fn (FeeAdjustmentRequest $row): string => match ($row->status) {
                    AdjustmentRequestStatus::Approved => 'good',
                    AdjustmentRequestStatus::Submitted => 'mute',
                    AdjustmentRequestStatus::Rejected => 'bad',
                }),
        ];
    }

    /** @return array{string, 'asc'|'desc'} */
    protected function defaultSort(): array
    {
        return ['id', 'desc'];
    }

    public function render(): View
    {
        return view('fees::livewire.refunds', ['tab' => 'write_offs', 'table' => $this->table(), 'asked' => null])->title(__('fees.refunds.title'));
    }
}
