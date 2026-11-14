<?php

declare(strict_types=1);

namespace Tests\Fixtures\Livewire;

use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\SelectFilter;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Tests\Fixtures\Actions\CloseFixtureParent;
use Tests\Fixtures\Models\FixtureParent;
use Tests\Fixtures\Models\FixtureStatus;

/**
 * A kit table over fixture_parents: one searchable sortable column, one filter, one permission-gated row action
 * that needs a reason. Served at /s/{school:slug}/fixture/things while fixtures are enabled.
 */
#[Layout('ui::layouts.school')]
class FixtureTable extends Component
{
    use RequiresPermission, WithDataTable;

    /** @return Builder<FixtureParent> */
    protected function query(): Builder
    {
        return FixtureParent::query();
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        return [
            Column::make('name', 'fixture.things.name')->sortable()->searchable(),
            Column::make('status', 'fixture.things.status')
                ->badge(fn (FixtureParent $row): string => $row->status === FixtureStatus::Open->value ? 'good' : 'mute'),
        ];
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        return [
            SelectFilter::make(
                'status',
                'fixture.things.status',
                fn (): array => ['open' => 'fixture.things.open', 'closed' => 'fixture.things.closed'],
                fn (Builder $query, string $value) => $query->where('status', $value),
            ),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('close', 'fixture.action.close')
                ->permission('fixture.things.create')
                ->confirm('fixture.things.close_confirm', reason: true)
                ->tone('danger')
                ->visible(fn (FixtureParent $row): bool => $row->status === FixtureStatus::Open->value)
                ->warning(fn (FixtureParent $row): ?string => $row->name === 'mine' ? 'fixture.things.close_own' : null)
                ->handle(function (FixtureParent $row, ?string $reason): void {
                    app(CloseFixtureParent::class)->handle($row);
                }),
        ];
    }

    public function render(): View
    {
        return view('ui::livewire.table-screen', ['title' => 'fixture.things.title', 'table' => $this->table()]);
    }
}
