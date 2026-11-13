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
     * Every sortable column (and the default sort's column) that is nullable in, or missing from, the table the screen's query reads. Needs a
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
            $nullable = [];
            foreach (Schema::getColumns($table) as $column) {
                $nullable[$column['name']] = $column['nullable'];
            }

            $sorted = [];
            foreach ($columns as $column) {
                if ($column instanceof Column && $column->isSortable()) {
                    $sorted[] = $column->key;
                }
            }

            // The sort used when the client picks none is applied as it stands, so it is checked too.
            $default = (new ReflectionMethod($component, 'defaultSort'))->invoke($component);
            if (is_array($default) && is_string($default[0] ?? null)) {
                $sorted[] = $default[0];
            }

            foreach (array_unique($sorted) as $key) {
                if (! array_key_exists($key, $nullable)) {
                    $problems[] = "{$class} sorts on [{$key}], which [{$table}] does not have";
                } elseif ($nullable[$key]) {
                    $problems[] = "{$class} sorts on [{$key}], which is nullable in [{$table}]";
                }
            }
        }

        return $problems;
    }
}
