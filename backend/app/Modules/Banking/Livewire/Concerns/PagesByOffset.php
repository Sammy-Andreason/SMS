<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Concerns;

use App\Platform\Ui\Table\WithPages;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A Banking list read a page at a time (the transfers and adjustments lists, the statements and a statement's lines):
 * offset and limit on the query, so its eager loads hold and earlier pages are never built, with the kit's Previous
 * and Next (WithPages, `page` in the URL). The query orders itself, ending on its id so a page never repeats a row.
 */
trait PagesByOffset
{
    use WithPages;

    /**
     * The current page of $query ($perPage rows; the page clamped to 1 at least), and whether more follow.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return array{list<TModel>, bool}
     */
    protected function documentsPage(Builder $query, int $perPage = 25): array
    {
        $this->page = max(1, $this->page);
        $rows = array_values($query->offset(($this->page - 1) * $perPage)->limit($perPage + 1)->get()->all());

        return [array_slice($rows, 0, $perPage), count($rows) > $perPage];
    }
}
