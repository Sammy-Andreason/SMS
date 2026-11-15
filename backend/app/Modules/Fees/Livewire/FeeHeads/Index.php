<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\FeeHeads;

use App\Modules\Fees\Actions\ArchiveFeeHead;
use App\Modules\Fees\Actions\RestoreFeeHead;
use App\Modules\Fees\Models\FeeHead;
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
 * `/fees/heads`: the school's fee heads in list order, with Archive and (on an archived row) Restore. A system head
 * (the opening balance) offers no archive. Fees setup throughout (fees.setup.manage), the list too.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    public const string PERMISSION = 'fees.setup.manage';

    /** @return Builder<FeeHead> */
    protected function query(): Builder
    {
        return FeeHead::query();
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();

        return [
            Column::make('position', 'fees.heads.position')->sortable(),
            Column::make('code', 'fees.heads.code')->sortable()->searchable()
                ->link(fn (FeeHead $row): string => route('fees.heads.edit', ['school' => $school, 'head' => $row])),
            Column::make('name', 'fees.heads.name')->sortable()->searchable(),
            Column::make('basis', 'fees.heads.basis')->format(fn (FeeHead $row): string => __('fees.basis.'.$row->basis->value)),
            Column::make('applies_to', 'fees.heads.applies_to')->format(fn (FeeHead $row): string => __('fees.applies_to.'.$row->applies_to->value)),
            Column::archivedStatus('fees.setup.status.label', 'fees.setup.status.active', 'fees.setup.status.archived'),
        ];
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        return [
            SelectFilter::archived('fees.setup.status.label', 'fees.setup.status.active', 'fees.setup.status.archived'),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return RowAction::archivePair(
            self::PERMISSION,
            'fees.heads',
            fn (FeeHead $row, ?string $reason) => app(ArchiveFeeHead::class)->handle($row, $reason),
            fn (FeeHead $row, ?string $reason) => app(RestoreFeeHead::class)->handle($row, $reason),
            archivable: fn (FeeHead $row): bool => $row->system_key === null,
        );
    }

    public function render(): View
    {
        return view('fees::livewire.setup-list', [
            'tab' => 'heads',
            'table' => $this->table(),
            'addUrl' => $this->addUrlFor(self::PERMISSION, 'fees.heads.create'),
            'addLabel' => 'fees.heads.add',
            'intro' => 'fees.heads.intro',
        ])->title(__('fees.setup.tabs.heads'));
    }
}
