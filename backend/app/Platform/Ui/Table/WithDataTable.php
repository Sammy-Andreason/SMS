<?php

declare(strict_types=1);

namespace App\Platform\Ui\Table;

use App\Platform\Audit\AuditReason;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Like;
use App\Platform\Http\FieldError;
use App\Platform\Ui\ApprovalsCount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use ReflectionClass;

/**
 * The kit's data table, for a Livewire component: search, select filters, sorting and cursor paging over a
 * scoped query, with permission-gated row actions. Everything the client sends (search, filters, sort, cursor:
 * all URL state) is checked against what the component declares before it reaches the query.
 *
 * A component implements query() and columns() (and optionally filters(), rowActions(), defaultSort(), which may
 * name a column with a JoinedSort) and renders `<x-ui::table :table="$this->table()"/>` (or passes table() to its
 * view). The kit reads columns(), filters() and rowActions() once per request, and rowActions() afresh after an
 * action ran (the action may have changed what applies to which row). It needs may() (RequiresPermission).
 */
trait WithDataTable
{
    #[Url]
    public string $search = '';

    /** @var array<array-key, mixed> filter key => chosen value */
    #[Url]
    public array $filterValues = [];

    #[Url]
    public ?string $cursor = null;

    #[Url]
    public string $sort = '';

    #[Url]
    public string $direction = '';

    /** The row action whose confirm dialog is open. Set only by askRowAction. */
    #[Locked]
    public ?string $confirmingAction = null;

    #[Locked]
    public ?string $confirmingRowId = null;

    public string $reason = '';

    /** @var list<Column>|null this request's columns() */
    private ?array $tableColumns = null;

    /** @var list<SelectFilter>|null this request's filters() */
    private ?array $tableFilters = null;

    /** @var list<RowAction>|null this request's rowActions(), until an action runs */
    private ?array $tableRowActions = null;

    /** Whether the request's access in this school grants $permission (RequiresPermission). */
    abstract protected function may(string $permission): bool;

    /**
     * The rows this screen may show, already scoped (the school scope applies through the model).
     *
     * @return Builder<covariant Model>
     */
    abstract protected function query(): Builder;

    /** @return list<Column> */
    abstract protected function columns(): array;

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        return [];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [];
    }

    /** A row's extra classes (a voided payment struck through), or null for none. */
    protected function rowClass(Model $row): ?string
    {
        return null;
    }

    /**
     * The sort when the client has chosen none: a sortable column (or the key) and a direction.
     *
     * @return array{string, 'asc'|'desc'}
     */
    protected function defaultSort(): array
    {
        foreach ($this->tableColumns() as $column) {
            if ($column->isSortable()) {
                return [$column->key, 'asc'];
            }
        }

        return [$this->query()->getModel()->getKeyName(), 'asc'];
    }

    /** A filter's default where the URL names none. */
    public function mountWithDataTable(): void
    {
        foreach ($this->tableFilters() as $filter) {
            if ($filter->default !== null && ! array_key_exists($filter->key, $this->filterValues)) {
                $this->filterValues[$filter->key] = $filter->default;
            }
        }
    }

    /**
     * A change to any URL state but the cursor (search, a filter, a screen's own) starts again at the first page.
     * It also drops a refused row action's message, as sorting, paging and the dialog do: Livewire keeps the error
     * bag between updates, and the message is about a list the person has since moved on from.
     */
    public function updatedWithDataTable(string $name): void
    {
        $property = explode('.', $name)[0];

        if ($property !== 'cursor' && in_array($property, self::urlProperties(), true)) {
            $this->cursor = null;
            $this->resetErrorBag('rowAction');
        }
    }

    /** Sorts by a sortable column; the same column again flips the direction. Anything else is ignored. */
    public function sortBy(string $key): void
    {
        if (! in_array($key, $this->sortableKeys(), true)) {
            return;
        }

        [$sort, $direction] = $this->currentSort();
        $this->sort = $key;
        $this->direction = $sort === $key && $direction === 'asc' ? 'desc' : 'asc';
        $this->cursor = null;
        $this->resetErrorBag('rowAction');
    }

    public function goToCursor(?string $cursor): void
    {
        $this->cursor = $cursor;
        $this->resetErrorBag('rowAction');
    }

    /** Opens the confirm dialog for an action that asks for one; runs any other action straight away. */
    public function askRowAction(string $key, string $rowId): void
    {
        [$action, $row] = $this->authorizeRowAction($key, $rowId);
        $this->resetErrorBag('rowAction');

        if ($action->confirmKey() === null) {
            $this->perform($action, $row, null);

            return;
        }

        $this->confirmingAction = $action->key;
        $this->confirmingRowId = $rowId;
        $this->reason = '';
        $this->resetErrorBag();
    }

    public function confirmRowAction(): void
    {
        if ($this->confirmingAction === null || $this->confirmingRowId === null) {
            return;
        }

        if ($this->runRowAction($this->confirmingAction, $this->confirmingRowId, $this->reason)) {
            // Not cancelRowAction(): that would drop the message of an Action that just refused.
            $this->confirmingAction = null;
            $this->confirmingRowId = null;
            $this->reason = '';
        }
    }

    public function cancelRowAction(): void
    {
        $this->confirmingAction = null;
        $this->confirmingRowId = null;
        $this->reason = '';
        $this->resetErrorBag(['reason', 'rowAction']);
    }

    /** 403 without the permission or where it does not apply, 404 outside this table's query; false: no usable reason. */
    public function runRowAction(string $key, string $rowId, ?string $reason = null): bool
    {
        [$action, $row] = $this->authorizeRowAction($key, $rowId);
        $this->resetErrorBag(['reason', 'rowAction']);

        $reason = AuditReason::normalise($reason);

        if ($action->needsReason() && mb_strlen($reason ?? '') < self::minReason()) {
            $this->addError('reason', __($action->reasonKey('required'), ['min' => self::minReason()]));

            return false;
        }

        // audit_events is insert-only: an over-long reason would stay for good.
        if (mb_strlen($reason ?? '') > self::maxReason()) {
            $this->addError('reason', __($action->reasonKey('too_long'), ['max' => self::maxReason()]));

            return false;
        }

        $this->perform($action, $row, $reason);

        return true;
    }

    /** What the table view renders. */
    protected function table(): TableView
    {
        $query = $this->query();
        $key = $query->getModel()->getKeyName();
        [$sort, $direction] = $this->currentSort();
        $searchable = array_values(array_filter($this->tableColumns(), fn (Column $column): bool => $column->isSearchable()));

        $this->applySearch($query, $searchable);
        $this->applyFilters($query);
        $joined = $this->joinedSortFor($sort);
        $joined?->apply($query);
        $orders = $this->sortOrders($query->getModel()->getTable(), $joined, $sort, $key);
        $this->applySort($query, array_keys($orders), $direction);

        $cursor = CursorGuard::accept($this->cursor, $query, $orders);
        if ($cursor === null) {
            $this->cursor = null;
        }

        // Never null: given null, Laravel's paginator reads the request's own ?cursor= instead (on a page load that
        // is the raw URL value just refused). An empty string decodes to no cursor: the first page.
        $page = $query->cursorPaginate(self::perPage(), ['*'], 'cursor', $cursor ?? '');
        $permitted = $this->permittedActions();
        $confirming = $this->confirmingAction === null ? null : $this->findAction($this->confirmingAction);
        $warning = null;
        if ($confirming !== null && $this->confirmingRowId !== null) {
            $confirmingRow = $this->query()->whereKey($this->confirmingRowId)->first();
            $warning = $confirmingRow === null ? null : $confirming->warningFor($confirmingRow);
        }

        return new TableView(
            columns: $this->tableColumns(),
            rows: array_values($page->items()),
            nextCursor: $page->nextCursor()?->encode(),
            previousCursor: $page->previousCursor()?->encode(),
            filters: $this->tableFilters(),
            searchable: $searchable !== [],
            sort: $sort,
            direction: $direction,
            hasActions: $permitted !== [],
            actionsFor: fn (Model $row): array => array_values(array_filter($permitted, fn (RowAction $action): bool => $action->isOfferedOn($row))),
            confirming: $confirming,
            confirmingWarning: $warning,
            maxReason: self::maxReason(),
            rowClass: fn (Model $row): ?string => $this->rowClass($row),
            emptyTitle: $this->emptyKey() !== null && $this->unfiltered() ? (string) __($this->emptyKey()) : null,
        );
    }

    /**
     * The empty list's title while nothing is searched and every filter is at its default (an inbox: "Nothing is
     * waiting for you."; live test M9), a translation key; null keeps the kit's "nothing matches" wording.
     */
    protected function emptyKey(): ?string
    {
        return null;
    }

    /** Whether nothing is searched and every filter is at its default. */
    private function unfiltered(): bool
    {
        foreach ($this->tableFilters() as $filter) {
            if (($this->filterValues[$filter->key] ?? null) !== $filter->default) {
                return false;
            }
        }

        return trim($this->search) === '';
    }

    protected static function perPage(): int
    {
        return 25;
    }

    protected static function minReason(): int
    {
        return 5;
    }

    protected static function maxReason(): int
    {
        return 500;
    }

    /**
     * @param  Builder<covariant Model>  $query
     * @param  list<Column>  $searchable
     */
    private function applySearch(Builder $query, array $searchable): void
    {
        $words = Like::words($this->search);

        if ($words === [] || $searchable === []) {
            return;
        }

        // Word by word: each word must match some search key ("Pema Dorji" over first and last name), in any order;
        // a typed % or _ is no wildcard (Like).
        foreach ($words as $word) {
            $pattern = Like::containing($word);

            $query->where(function (Builder $inner) use ($searchable, $pattern): void {
                foreach ($searchable as $column) {
                    foreach ($column->searchKeys() as $searchKey) {
                        $inner->orWhere($searchKey, 'ilike', $pattern);
                    }
                }
            });
        }
    }

    /**
     * Each filter's value, or its default where the client sent none. SelectFilter::ALL, or an explicit empty value,
     * means all: neither is among a filter's options, so nothing is applied.
     *
     * @param  Builder<covariant Model>  $query
     */
    private function applyFilters(Builder $query): void
    {
        foreach ($this->tableFilters() as $filter) {
            $value = array_key_exists($filter->key, $this->filterValues) ? $this->filterValues[$filter->key] : $filter->default;

            if (is_string($value) && $filter->allows($value)) {
                $filter->apply($query, $value);
            }
        }
    }

    /** The joined sort of the column sorted on, if it sorts on another table's value. */
    private function joinedSortFor(string $sort): ?JoinedSort
    {
        foreach ($this->tableColumns() as $column) {
            if ($column->key === $sort && $column->isSortable()) {
                return $column->joinedSort();
            }
        }

        return null;
    }

    /**
     * What the rows are ordered by, in order, each with the table and column its value is (for the cursor check):
     * the sort column of $table, or a joined sort's value (joined onto the query by table()) and its next column;
     * the key last, which breaks ties, so a sort column with repeated values still pages without gaps or repeats.
     *
     * @return array<string, array{string, string}> order name => [table, column]
     */
    private function sortOrders(string $table, ?JoinedSort $joined, string $sort, string $key): array
    {
        if ($joined === null) {
            return [$sort => [$table, $sort], $key => [$table, $key]];
        }

        $orders = [$joined->alias => [$joined->table, $joined->column]];
        if ($joined->then !== null) {
            $orders[$joined->then] = [$table, $joined->then];
        }

        return [...$orders, $key => [$table, $key]];
    }

    /**
     * @param  Builder<covariant Model>  $query
     * @param  list<string>  $orders
     * @param  'asc'|'desc'  $direction
     */
    private function applySort(Builder $query, array $orders, string $direction): void
    {
        $query->reorder();

        foreach ($orders as $order) {
            $query->orderBy($order, $direction);
        }
    }

    /** @return list<string> the component's #[Url] properties: this table's and any of the screen's own */
    private static function urlProperties(): array
    {
        $names = [];

        foreach ((new ReflectionClass(static::class))->getProperties() as $property) {
            if ($property->getAttributes(Url::class) !== []) {
                $names[] = $property->getName();
            }
        }

        return $names;
    }

    /** @return list<Column> */
    private function tableColumns(): array
    {
        return $this->tableColumns ??= $this->columns();
    }

    /** @return list<SelectFilter> */
    private function tableFilters(): array
    {
        return $this->tableFilters ??= $this->filters();
    }

    /** @return list<RowAction> */
    private function tableRowActions(): array
    {
        return $this->tableRowActions ??= $this->rowActions();
    }

    /** @return array{string, 'asc'|'desc'} */
    private function currentSort(): array
    {
        if (in_array($this->sort, $this->sortableKeys(), true)) {
            return [$this->sort, $this->direction === 'desc' ? 'desc' : 'asc'];
        }

        return $this->defaultSort();
    }

    /** @return list<string> */
    private function sortableKeys(): array
    {
        return array_values(array_map(
            fn (Column $column): string => $column->key,
            array_filter($this->tableColumns(), fn (Column $column): bool => $column->isSortable()),
        ));
    }

    /** @return list<RowAction> the row actions the user's access here permits */
    private function permittedActions(): array
    {
        return array_values(array_filter($this->tableRowActions(), fn (RowAction $action): bool => $this->may($action->requiredPermission())));
    }

    private function findAction(string $key): ?RowAction
    {
        foreach ($this->tableRowActions() as $action) {
            if ($action->key === $key) {
                return $action;
            }
        }

        return null;
    }

    /** @return array{RowAction, Model} */
    private function authorizeRowAction(string $key, string $rowId): array
    {
        $action = $this->findAction($key) ?? abort(404);

        if (! $this->may($action->requiredPermission())) {
            abort(403);
        }

        if (! Str::isUuid($rowId)) {
            abort(404);
        }

        try {
            $row = $this->query()->whereKey($rowId)->firstOrFail();
        } catch (ModelNotFoundException) {
            abort(404);
        }

        if (! $action->appliesTo($row)) {
            abort(403);
        }

        return [$action, $row];
    }

    private function perform(RowAction $action, Model $row, ?string $reason): void
    {
        try {
            $action->run($row, $reason);
            if ($action->doneKey() !== null) {
                session()->now('status', (string) __($action->doneKey()));
            }
            // A decision lowers the menu's "Approvals (n)", which sits outside this component (browser re-check, minor 2).
            $count = app(ApprovalsCount::class)->afresh(AccessContext::current());
            if ($count !== null) {
                $this->dispatch(ApprovalsCount::EVENT, label: $count);
            }
        } catch (FieldError $e) {
            // An Action's own refusal (a rule about this row), shown above the table.
            $this->addError('rowAction', $e->message());
        } finally {
            // What applies to which row may have changed: the render after this asks rowActions() again.
            $this->tableRowActions = null;
        }
    }
}
