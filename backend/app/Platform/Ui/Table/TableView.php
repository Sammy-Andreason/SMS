<?php

declare(strict_types=1);

namespace App\Platform\Ui\Table;

use Closure;
use Illuminate\Database\Eloquent\Model;

final readonly class TableView
{
    /**
     * @param  list<Column>  $columns
     * @param  list<Model>  $rows
     * @param  list<SelectFilter>  $filters
     * @param  Closure(Model): list<RowAction>  $actionsFor  the permitted actions that apply to a row
     * @param  string|null  $confirmingWarning  the open dialog's extra warning for its row, already translated
     * @param  (Closure(Model): ?string)|null  $rowClass  extra classes for a row (a voided one struck through)
     * @param  string|null  $emptyTitle  the empty list's own words while nothing is searched or filtered (an inbox's), translated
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
        public ?string $confirmingWarning,
        public int $maxReason,
        private ?Closure $rowClass = null,
        public ?string $emptyTitle = null,
    ) {}

    /**
     * The same view showing $rows instead: for a screen that arranges its one page itself (the Roles list, in an order
     * no column of its table gives).
     *
     * @param  list<Model>  $rows
     */
    public function withRows(array $rows): self
    {
        return new self($this->columns, $rows, $this->nextCursor, $this->previousCursor, $this->filters, $this->searchable, $this->sort,
            $this->direction, $this->hasActions, $this->actionsFor, $this->confirming, $this->confirmingWarning, $this->maxReason,
            $this->rowClass, $this->emptyTitle);
    }

    /** The row's extra classes, or null. */
    public function rowClass(Model $row): ?string
    {
        return $this->rowClass === null ? null : ($this->rowClass)($row);
    }

    /** @return list<RowAction> */
    public function actionsFor(Model $row): array
    {
        return ($this->actionsFor)($row);
    }
}
