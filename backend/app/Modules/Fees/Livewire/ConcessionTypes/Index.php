<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\ConcessionTypes;

use App\Modules\Fees\Actions\ArchiveConcessionType;
use App\Modules\Fees\Actions\RestoreConcessionType;
use App\Modules\Fees\Models\FeeConcessionType;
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

/** `/fees/concession-types`: the school's concession types (D11), with Archive and Restore (fees.setup.manage). */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    public const string PERMISSION = 'fees.setup.manage';

    /** @return Builder<FeeConcessionType> */
    protected function query(): Builder
    {
        return FeeConcessionType::query();
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();

        return [
            Column::make('name', 'fees.types.name')->sortable()->searchable()
                ->link(fn (FeeConcessionType $row): string => route('fees.concession-types.edit', ['school' => $school, 'type' => $row])),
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
            'fees.types',
            fn (FeeConcessionType $row, ?string $reason) => app(ArchiveConcessionType::class)->handle($row, $reason),
            fn (FeeConcessionType $row, ?string $reason) => app(RestoreConcessionType::class)->handle($row, $reason),
            archivable: fn (FeeConcessionType $row): bool => $row->system_key === null,
        );
    }

    public function render(): View
    {
        return view('fees::livewire.setup-list', [
            'tab' => 'types',
            'table' => $this->table(),
            'addUrl' => $this->addUrlFor(self::PERMISSION, 'fees.concession-types.create'),
            'addLabel' => 'fees.types.add',
            'intro' => 'fees.types.intro',
        ])->title(__('fees.setup.tabs.types'));
    }
}
