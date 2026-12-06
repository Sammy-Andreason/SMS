<?php

declare(strict_types=1);

namespace App\Platform\Ui\Table;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Url;

/**
 * Previous and Next over a report's rows read as a stream (beside WithExport): `page` in the URL, back to 1 whenever
 * any other property changes, never below 1; pageOf() reads the rows before the page and passes over them (a running
 * balance needs them), and stops one row after it; pageOfQuery() reads one page of a query with offset and limit.
 */
trait WithPages
{
    #[Url]
    public int $page = 1;

    public function updatedWithPages(string $name): void
    {
        if ($name !== 'page') {
            $this->page = 1;
        }
    }

    public function nextPage(): void
    {
        $this->page++;
    }

    public function previousPage(): void
    {
        $this->page = max(1, $this->page - 1);
    }

    /**
     * The current page of $rows ($perPage of them; the page clamped to 1 at least), and whether more follow.
     *
     * @template TRow
     *
     * @param  iterable<TRow>  $rows
     * @return array{list<TRow>, bool}
     */
    protected function pageOf(iterable $rows, int $perPage): array
    {
        $this->page = max(1, $this->page);
        $skip = ($this->page - 1) * $perPage;
        $kept = [];
        foreach ($rows as $row) {
            if ($skip-- > 0) {
                continue;
            }
            if (count($kept) === $perPage) {
                return [$kept, true];
            }
            $kept[] = $row;
        }

        return [$kept, false];
    }

    /**
     * The current page of $query ($perPage rows; the page clamped to 1 at least), and whether more follow: read with
     * offset and limit, so the query's eager loads hold and earlier pages are never built. The query orders itself,
     * ending on its id so a page never repeats a row (the Banking lists and statements).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return array{list<TModel>, bool}
     */
    protected function pageOfQuery(Builder $query, int $perPage = 25): array
    {
        $this->page = max(1, $this->page);
        $rows = array_values($query->offset(($this->page - 1) * $perPage)->limit($perPage + 1)->get()->all());

        return [array_slice($rows, 0, $perPage), count($rows) > $perPage];
    }
}
