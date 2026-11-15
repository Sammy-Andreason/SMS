<?php

declare(strict_types=1);

use App\Platform\Database\SchemaInspector;
use App\Platform\Money\MoneyCast;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\Models\FixtureMoney;
use Tests\Fixtures\Models\FixtureUncastMoney;
use Tests\Fixtures\Models\FixtureVoucher;
use Tests\Support\ModelWalker;

/**
 * Every money column (`amount`, `*_amount`) of a model's table that the model does not cast with MoneyCast, as
 * "Class::column": an Action must get Money, never a bare int, from a model (Phase A review M8).
 *
 * @param  array<string, string>  $roots
 * @return list<string>
 */
function uncastMoneyColumns(array $roots = ModelWalker::APP): array
{
    $found = [];

    foreach (ModelWalker::models($roots) as $class) {
        $model = new $class;
        $casts = $model->getCasts();

        foreach (Schema::getColumnListing($model->getTable()) as $column) {
            if (SchemaInspector::isMoneyColumn($column) && ($casts[$column] ?? null) !== MoneyCast::class) {
                $found[] = "{$class}::{$column}";
            }
        }
    }

    sort($found);

    return $found;
}

it('casts every money column of every model with MoneyCast', function (): void {
    expect(uncastMoneyColumns())->toBe([]);
});

it('reports a money column a model leaves uncast (canary)', function (): void {
    expect(uncastMoneyColumns(ModelWalker::FIXTURES))->toBe([FixtureUncastMoney::class.'::paid_amount', FixtureUncastMoney::class.'::refund_amount'])
        // The walk reached the fixtures that do cast theirs.
        ->and(ModelWalker::models(ModelWalker::FIXTURES))->toContain(FixtureMoney::class, FixtureVoucher::class);
});
