<?php

declare(strict_types=1);

namespace App\Platform\Ui\Table;

use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Throwable;

/**
 * The kit's data table, for a Livewire component: search, select filters, sorting and cursor paging over a
 * scoped query, with permission-gated row actions. Everything the client sends (search, filters, sort, cursor:
 * all URL state) is checked against what the component declares before it reaches the query.
 *
 * A component implements query() and columns() (and optionally filters(), rowActions(), defaultSort()) and
 * renders `<x-ui::table :table="$this->table()"/>` (or passes table() to its view).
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

    /**
     * The sort when the client has chosen none: a sortable column (or the key) and a direction.
     *
     * @return array{string, 'asc'|'desc'}
     */
    protected function defaultSort(): array
    {
        foreach ($this->columns() as $column) {
            if ($column->isSortable()) {
                return [$column->key, 'asc'];
            }
        }

        return [$this->query()->getModel()->getKeyName(), 'asc'];
    }

    public function updatedSearch(): void
    {
        $this->cursor = null;
    }

    public function updatedFilterValues(): void
    {
        $this->cursor = null;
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
    }

    public function goToCursor(?string $cursor): void
    {
        $this->cursor = $cursor;
    }

    /** Opens the confirm dialog for an action that asks for one; runs any other action straight away. */
    public function askRowAction(string $key, string $rowId): void
    {
        [$action, $row] = $this->authorizeRowAction($key, $rowId);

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

        if ($this->attemptRowAction($this->confirmingAction, $this->confirmingRowId, $this->reason)) {
            $this->cancelRowAction();
        }
    }

    public function cancelRowAction(): void
    {
        $this->confirmingAction = null;
        $this->confirmingRowId = null;
        $this->reason = '';
    }

    /**
     * Runs a row action: 403 unless the user's access here grants its permission (or it does not apply to the
     * row), 404 unless the row is in this table's scoped query (another school's id is not found), and a reason
     * of at least MIN_REASON characters when the action asks for one.
     */
    public function runRowAction(string $key, string $rowId, ?string $reason = null): void
    {
        $this->attemptRowAction($key, $rowId, $reason);
    }

    /** What the table view renders. */
    protected function table(): TableView
    {
        $columns = $this->columns();
        $filters = $this->filters();
        $query = $this->query();
        $key = $query->getModel()->getKeyName();
        [$sort, $direction] = $this->currentSort();

        $term = mb_substr(trim($this->search), 0, 100);
        $searchable = array_values(array_filter($columns, fn (Column $column): bool => $column->isSearchable()));

        if ($term !== '' && $searchable !== []) {
            // Literal: a typed % or _ is not a wildcard (backslash is Postgres's default LIKE escape).
            $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';

            $query->where(function (Builder $inner) use ($searchable, $pattern): void {
                foreach ($searchable as $column) {
                    $inner->orWhere($column->key, 'ilike', $pattern);
                }
            });
        }

        foreach ($filters as $filter) {
            $value = $this->filterValues[$filter->key] ?? null;

            if (is_string($value) && $filter->allows($value)) {
                $filter->apply($query, $value);
            }
        }

        // The key breaks ties, so a sort column with repeated values still pages without gaps or repeats.
        $query->reorder()->orderBy($sort, $direction);
        if ($sort !== $key) {
            $query->orderBy($key, $direction);
        }

        // Never null: given null, Laravel's paginator reads the request's own ?cursor= instead (on a page load that
        // is the raw URL value this method has just refused). An empty string decodes to no cursor: the first page.
        $page = $query->cursorPaginate(self::perPage(), ['*'], 'cursor', $this->validCursor($query, [$sort, $key]) ?? '');
        $permitted = $this->permittedActions();

        return new TableView(
            columns: $columns,
            rows: array_values($page->items()),
            nextCursor: $page->nextCursor()?->encode(),
            previousCursor: $page->previousCursor()?->encode(),
            filters: $filters,
            searchable: $searchable !== [],
            sort: $sort,
            direction: $direction,
            hasActions: $permitted !== [],
            actionsFor: fn (Model $row): array => array_values(array_filter($permitted, fn (RowAction $action): bool => $action->appliesTo($row))),
            confirming: $this->confirmingAction === null ? null : $this->findAction($this->confirmingAction),
        );
    }

    protected static function perPage(): int
    {
        return 25;
    }

    protected static function minReason(): int
    {
        return 5;
    }

    /** runRowAction, saying whether the reason was accepted (false leaves the dialog open with its error). */
    private function attemptRowAction(string $key, string $rowId, ?string $reason): bool
    {
        [$action, $row] = $this->authorizeRowAction($key, $rowId);
        $this->resetErrorBag(['reason', 'rowAction']);

        $reason = $reason === null ? '' : trim($reason);

        if ($action->needsReason() && mb_strlen($reason) < self::minReason()) {
            $this->addError('reason', __('ui.confirm.reason_required', ['min' => self::minReason()]));

            return false;
        }

        $this->perform($action, $row, $reason === '' ? null : $reason);

        return true;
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
            array_filter($this->columns(), fn (Column $column): bool => $column->isSortable()),
        ));
    }

    /**
     * The client's cursor if it is one this sort could have produced; otherwise the first page. Each value must
     * also be valid input for its column's type (Postgres's pg_input_is_valid, which reports instead of raising):
     * a forged "not a date" on a date column would otherwise fail the query, and abort the request's transaction.
     *
     * @param  Builder<covariant Model>  $query
     * @param  list<string>  $columns
     */
    private function validCursor(Builder $query, array $columns): ?Cursor
    {
        if ($this->cursor === null || $this->cursor === '') {
            return null;
        }

        try {
            $cursor = Cursor::fromEncoded($this->cursor);
        } catch (Throwable) {
            return null;
        }

        if (! $cursor instanceof Cursor) {
            return null;
        }

        $parameters = $cursor->toArray();
        unset($parameters['_pointsToNextItems']);

        foreach (array_unique($columns) as $column) {
            if (! array_key_exists($column, $parameters) || ! is_scalar($parameters[$column])) {
                return null;
            }
        }

        $key = end($columns);
        $id = $parameters[$key] ?? null;

        // Postgres rejects a malformed uuid with an error, not an empty page.
        if (count($parameters) !== count(array_unique($columns)) || ! is_string($id) || ! Str::isUuid($id)) {
            return null;
        }

        foreach (array_unique($columns) as $column) {
            $value = $parameters[$column];

            if (! is_scalar($value) || ! self::validInputFor($query, $column, is_bool($value) ? ($value ? 'true' : 'false') : (string) $value)) {
                return null;
            }
        }

        return $cursor;
    }

    /**
     * Whether $value is valid input for the type of the query table's column (false for a column it lacks).
     *
     * @param  Builder<covariant Model>  $query
     */
    private static function validInputFor(Builder $query, string $column, string $value): bool
    {
        $row = $query->getConnection()->selectOne(
            'select pg_input_is_valid(?, format_type(a.atttypid, a.atttypmod)) as valid from pg_attribute a '
            .'where a.attrelid = to_regclass(?) and a.attname = ? and a.attnum > 0 and not a.attisdropped',
            [$value, $query->getModel()->getTable(), $column],
        );

        return is_object($row) && ($row->valid ?? false) === true;
    }

    /** @return list<RowAction> the row actions the user's access here permits */
    private function permittedActions(): array
    {
        $access = $this->access();

        if ($access === null) {
            return [];
        }

        return array_values(array_filter($this->rowActions(), fn (RowAction $action): bool => $access->can($action->requiredPermission())));
    }

    private function findAction(string $key): ?RowAction
    {
        foreach ($this->rowActions() as $action) {
            if ($action->key === $key) {
                return $action;
            }
        }

        return null;
    }

    private function access(): ?AccessContext
    {
        $access = app()->bound(AccessContext::class) ? app(AccessContext::class) : null;

        return $access instanceof AccessContext ? $access : null;
    }

    /** @return array{RowAction, Model} */
    private function authorizeRowAction(string $key, string $rowId): array
    {
        $action = $this->findAction($key) ?? abort(404);

        if (! $this->access()?->can($action->requiredPermission())) {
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
        } catch (FieldError $e) {
            // An Action's own refusal (a rule about this row), shown above the table.
            $this->addError('rowAction', __($e->messageKey));
        }
    }
}
