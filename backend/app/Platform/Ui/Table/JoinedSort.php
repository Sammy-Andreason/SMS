<?php

declare(strict_types=1);

namespace App\Platform\Ui\Table;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * How a kit table column sorts on a value of another table (a class's position, for sections or students). The
 * kit inner-joins $rows on `$rowKey = <own table>.$localKey` only while this sort is chosen, selects the value as
 * $alias, and sorts and pages on it (then on $then, then the key). Declared, so the guard rail can check it as it
 * checks an own column: $table.$column and the own $localKey and $then must be NOT NULL.
 *
 * The contract the screen keeps: $rows holds exactly one row per row of the screen's query (it is an inner join;
 * a missing row would hide that row while this sort is chosen, a second would list it twice). Joined through a
 * subquery that exposes only the key and the value, so no column of the screen's own query becomes ambiguous.
 */
final readonly class JoinedSort
{
    private const string KEY = 'kit_sort_key';

    private const string VALUE = 'kit_sort_value';

    /**
     * @param  Closure(): Builder<covariant Model>  $rows
     */
    private function __construct(
        public string $alias,
        private Closure $rows,
        public string $rowKey,
        public string $localKey,
        public string $table,
        public string $column,
        public ?string $then = null,
    ) {}

    /**
     * @param  string  $alias  the sort value's name in the query and the cursor (letters and underscores)
     * @param  Closure(): Builder<covariant Model>  $rows  the rows to join (scoped, as any query of the screen's)
     * @param  string  $rowKey  the column of $rows matched to $localKey (qualified, as `classes.id`)
     * @param  string  $localKey  the column of the screen's own table it joins on (NOT NULL)
     * @param  string  $table  the table whose $column is the sort value (NOT NULL), as $rows reads it
     */
    public static function make(string $alias, Closure $rows, string $rowKey, string $localKey, string $table, string $column): self
    {
        if (preg_match('/^[a-z][a-z_]*$/', $alias) !== 1) {
            throw new LogicException("A joined sort's alias must be letters and underscores, not [{$alias}].");
        }

        return new self($alias, $rows, $rowKey, $localKey, $table, $column);
    }

    /** Sorts next on $column of the screen's own table (NOT NULL), before the key. */
    public function then(string $column): self
    {
        // Not clone-with: that is PHP 8.5 syntax, and composer.json allows 8.3.
        return new self($this->alias, $this->rows, $this->rowKey, $this->localKey, $this->table, $this->column, $column);
    }

    /**
     * Joins the value onto $query (the screen's own query) and selects it as the alias.
     *
     * @param  Builder<covariant Model>  $query
     */
    public function apply(Builder $query): void
    {
        $model = $query->getModel();
        $as = 'kit_sort_'.$this->alias;
        $rows = ($this->rows)()->select([$this->rowKey.' as '.self::KEY, $this->table.'.'.$this->column.' as '.self::VALUE]);

        if ($query->getQuery()->columns === null) {
            $query->select($model->qualifyColumn('*'));
        }

        $query->joinSub($rows, $as, $as.'.'.self::KEY, '=', $model->qualifyColumn($this->localKey))
            ->addSelect($as.'.'.self::VALUE.' as '.$this->alias);
    }
}
