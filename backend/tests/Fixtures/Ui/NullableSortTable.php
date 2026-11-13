<?php

declare(strict_types=1);

namespace Tests\Fixtures\Ui;

use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Component;
use Tests\Fixtures\Models\FixtureAudited;

/**
 * Canary for KitTablesTest: a kit table sorting on a nullable column and on one its table lacks. Kept outside any
 * Livewire directory, so the real component walks never see it.
 */
class NullableSortTable extends Component
{
    use WithDataTable;

    /** @return Builder<FixtureAudited> */
    protected function query(): Builder
    {
        return FixtureAudited::query();
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        return [
            Column::make('name', 'fixture.things.name')->sortable(),
            Column::make('archived_at', 'fixture.things.name')->sortable(),
            Column::make('no_such_column', 'fixture.things.name')->sortable(),
            Column::make('cid', 'fixture.things.name'),
        ];
    }

    public function render(): View
    {
        return view('ui::livewire.table-screen', ['title' => 'fixture.things.title', 'table' => $this->table()]);
    }
}
