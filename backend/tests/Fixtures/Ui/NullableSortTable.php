<?php

declare(strict_types=1);

namespace Tests\Fixtures\Ui;

use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\JoinedSort;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Component;
use Tests\Fixtures\Models\FixtureAudited;

/**
 * Canary for KitTablesTest: a kit table sorting on a nullable column, on one its table lacks, and by default on
 * a nullable column no header offers; and joined sorts on a nullable value, own key and next column. Kept outside any
 * Livewire directory, so the real component walks never see it.
 */
class NullableSortTable extends Component
{
    use RequiresPermission, WithDataTable;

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
            // A value that is nullable where it lives.
            Column::make('joined_value', 'fixture.things.name')->sortable(JoinedSort::make('joined_value', fn (): Builder => FixtureAudited::query(), 'fixture_audited.id', 'id', 'fixture_audited', 'cid')),
            // A NOT NULL value, joined on a nullable own column and sorted next on another.
            Column::make('joined_on_nullable', 'fixture.things.name')->sortable(JoinedSort::make('joined_name', fn (): Builder => FixtureAudited::query(), 'fixture_audited.id', 'cid', 'fixture_audited', 'name')->then('archived_at')),
        ];
    }

    /**
     * A default sort on a column no header offers, and a nullable one.
     *
     * @return array{string, 'asc'|'desc'}
     */
    protected function defaultSort(): array
    {
        return ['cid', 'asc'];
    }

    public function render(): View
    {
        return view('ui::livewire.table-screen', ['title' => 'fixture.things.title', 'table' => $this->table()]);
    }
}
