<?php

declare(strict_types=1);

namespace App\Platform\Ui\Table;

use Closure;
use Illuminate\Database\Eloquent\Model;

/** What a kit table renders (`<x-ui::table :table="..."/>`): built by WithDataTable::table() on each render. */
final readonly class TableView
{
    /**
     * @param  list<Column>  $columns
     * @param  list<Model>  $rows
     * @param  list<SelectFilter>  $filters
     * @param  Closure(Model): list<RowAction>  $actionsFor  the permitted actions that apply to a row
     */
    public function __construct(
        public array $columns,
        public array $rows,
        public ?string $nextCursor,
        public ?string $previousCursor,
        public array $filters,
        public bool $searchable,
        public string $sort,
        public string $direction,
        public bool $hasActions,
        private Closure $actionsFor,
        public ?RowAction $confirming,
    ) {}

    /** @return list<RowAction> */
    public function actionsFor(Model $row): array
    {
        return ($this->actionsFor)($row);
    }
}
