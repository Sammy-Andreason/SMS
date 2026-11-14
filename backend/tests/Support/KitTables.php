<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Livewire\Component;
use LogicException;
use ReflectionMethod;

/** The kit's data-table screens (components using WithDataTable) and what their declared columns sort on. */
final class KitTables
{
    /**
     * @param  list<class-string<Component>>  $components
     * @return list<class-string<Component>>
     */
    public static function components(array $components): array
    {
        return array_values(array_filter($components, fn (string $class): bool => in_array(WithDataTable::class, class_uses_recursive($class), true)));
    }

    /**
     * Every sortable column (and the default sort's column) that is nullable in, or missing from, the table the screen's query reads;
     * for a joined sort, its value's column and the own columns it joins and sorts on. Needs a
     * current school (a screen's query may read its own state from the database).
     *
     * @param  list<class-string<Component>>  $components
     * @return list<string>
     */
    public static function nullableSortColumns(array $components): array
    {
        $problems = [];

        foreach ($components as $class) {
            $component = new $class;

            $query = (new ReflectionMethod($component, 'query'))->invoke($component);
            $columns = (new ReflectionMethod($component, 'columns'))->invoke($component);

            if (! $query instanceof Builder || ! is_array($columns)) {
                throw new LogicException("[{$class}] is not a kit table.");
            }

            /** @var Model $model */
            $model = $query->getModel();
            $table = $model->getTable();

            /** @var array<string, Column> $sortable key => column */
            $sortable = [];
            foreach ($columns as $column) {
                if ($column instanceof Column && $column->isSortable()) {
                    $sortable[$column->key] = $column;
                }
            }

            // The sort used when the client picks none is applied as it stands, so it is checked too.
            $default = (new ReflectionMethod($component, 'defaultSort'))->invoke($component);
            $sorted = array_keys($sortable);
            if (is_array($default) && is_string($default[0] ?? null)) {
                $sorted[] = $default[0];
            }

            foreach (array_unique($sorted) as $key) {
                $joined = ($sortable[$key] ?? null)?->joinedSort();

                // A joined sort: its value in the joined table, and the own columns it joins on and sorts on next.
                $checks = $joined === null ? [[$table, $key]] : [[$joined->table, $joined->column], [$table, $joined->localKey]];
                if ($joined?->then !== null) {
                    $checks[] = [$table, $joined->then];
                }

                foreach ($checks as [$checkedTable, $checkedColumn]) {
                    $problem = self::nullability($checkedTable, $checkedColumn);
                    if ($problem !== null) {
                        $problems[] = "{$class} sorts on [{$checkedColumn}], which {$problem} [{$checkedTable}]";
                    }
                }
            }
        }

        return $problems;
    }

    /** Why $table.$column cannot be sorted on ("is nullable in", "does not have"), or null when it can. */
    private static function nullability(string $table, string $column): ?string
    {
        foreach (Schema::getColumns($table) as $found) {
            if ($found['name'] === $column) {
                return $found['nullable'] ? 'is nullable in' : null;
            }
        }

        return 'is missing from';
    }
}
