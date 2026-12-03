<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\Concessions;

use App\Modules\Fees\ConcessionStatus;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Support\ConcessionLabel;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\SelectFilter;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/fees/concessions` (design 7.1): every concession with its status, newest start first, and Propose
 * (fees.concession.manage). A concession is decided on the approvals screen, by the principal.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    /** @return Builder<FeeConcession> */
    protected function query(): Builder
    {
        return FeeConcession::query()->with(['feeEnrolment.enrolment.student', 'type', 'head']);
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
            Column::make('status', 'fees.concessions.status')
                ->format(fn (FeeConcession $row): string => (string) __('fees.concessions.status_'.$row->status->value))
                ->badge(fn (FeeConcession $row): string => match ($row->status) {
                    ConcessionStatus::Approved => 'good',
                    ConcessionStatus::Submitted, ConcessionStatus::Draft => 'warn',
                    ConcessionStatus::Rejected, ConcessionStatus::Ended => 'mute',
                }),
        ];
    }

    /** @return array{string, 'asc'|'desc'} */
    protected function defaultSort(): array
    {
        return ['from_month', 'desc'];
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        $options = [];
        foreach (ConcessionStatus::cases() as $status) {
            $options[$status->value] = 'fees.concessions.status_'.$status->value;
        }

        return [
            SelectFilter::make('status', 'fees.concessions.status', fn (): array => $options, fn (Builder $query, string $value) => $query->where('status', $value)),
        ];
    }

    public function render(): View
    {
        return view('ui::livewire.table-screen', [
            'eyebrow' => 'fees.setup.eyebrow',
            'title' => 'fees.concessions.title',
            'subtitle' => 'fees.concessions.intro',
            'table' => $this->table(),
            'addUrl' => $this->addUrlFor(FeesPermission::CONCESSION_MANAGE, 'fees.concessions.create'),
            'addLabel' => 'fees.concessions.propose',
        ])->title(__('fees.concessions.title'));
    }
}
