<?php

declare(strict_types=1);

namespace App\Platform\Ui\Table;

use Livewire\Attributes\Url;

/**
 * Previous and Next over a report's rows read as a stream (beside WithExport): `page` in the URL, back to 1 whenever
 * any other property changes, never below 1; pageOf() reads the rows before the page and passes over them (a running
 * balance needs them), and stops one row after it.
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
}
