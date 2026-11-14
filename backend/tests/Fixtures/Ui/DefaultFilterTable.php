<?php

declare(strict_types=1);

namespace Tests\Fixtures\Ui;

use App\Platform\Ui\Table\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use Tests\Fixtures\Livewire\FixtureTable;

/**
 * FixtureTable with a status filter that defaults to open, and a name filter whose labels are the rows' own names
 * (literal text, never translated). Kept outside any Livewire directory, so the real component walks never see it.
 */
class DefaultFilterTable extends FixtureTable
{
    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        return [
            SelectFilter::make(
                'status',
                'fixture.things.status',
                fn (): array => ['open' => 'fixture.things.open', 'closed' => 'fixture.things.closed'],
                fn (Builder $query, string $value) => $query->where('status', $value),
            )->default('open'),
            SelectFilter::make(
                'name',
                'fixture.things.name',
                // A name that happens to be a translation key must still be shown as typed.
                fn (): array => ['ui.form.save' => 'ui.form.save', 'plain' => 'plain'],
                fn (Builder $query, string $value) => $query->where('name', $value),
            )->literalLabels(),
        ];
    }
}
