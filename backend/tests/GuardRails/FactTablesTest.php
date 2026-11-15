<?php

declare(strict_types=1);

use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Database\SchemaInspector;
use Illuminate\Database\Eloquent\Model;
use Tests\Fixtures\Models\FixtureFrozen;
use Tests\Fixtures\Models\FixtureFrozenExit;
use Tests\Fixtures\Models\FixtureFrozenWhen;
use Tests\Fixtures\Models\FixtureInsertOnly;
use Tests\Support\ModelWalker;

/**
 * Each Fact model's table under $roots that the app role may change: table => problems.
 *
 * @param  array<string, string>  $roots
 * @return array<string, list<string>>
 */
function unprotectedFactTables(array $roots = ModelWalker::APP): array
{
    $found = [];

    foreach (ModelWalker::tenantModels($roots) as $class) {
        $attributes = (new ReflectionClass($class))->getAttributes(Classified::class);

        if (isset($attributes[0]) && $attributes[0]->newInstance()->class === DataClass::Fact) {
            /** @var Model $model */
            $model = new $class;
            $problems = SchemaInspector::factTableProblems($model->getTable());

            if ($problems !== []) {
                $found[$model->getTable()] = $problems;
            }
        }
    }

    return $found;
}

it('gives every Fact table no update grant or the freeze trigger', function (): void {
    expect(unprotectedFactTables())->toBe([]);
});

it('excuses only the two legacy insert-only tables from the insert-only trigger', function (): void {
    // audit_events and files revoked their grants before insertOnly() existed (their migrations have run).
    expect(SchemaInspector::LEGACY_INSERT_ONLY)->toBe(['audit_events', 'files']);
});

it('reports a Fact table the app role may update or delete (canary)', function (): void {
    $found = unprotectedFactTables(ModelWalker::FIXTURES);

    expect(array_keys($found))->toBe(['fixture_loose_facts', 'fixture_revoked_facts'])
        ->and($found['fixture_loose_facts'])->toBe([
            'sms_app may DELETE',
            'sms_app may UPDATE and there is no enabled fixture_loose_facts_freeze trigger',
        ])
        // Revoked grants alone are not enough for a new table: the owner could still change its rows.
        ->and($found['fixture_revoked_facts'])->toBe(['there is no enabled fixture_revoked_facts_insert_only trigger']);

    // The protected fixtures are there and pass: insert-only, frozen, and frozen on a condition.
    foreach ([FixtureInsertOnly::class, FixtureFrozen::class, FixtureFrozenWhen::class, FixtureFrozenExit::class] as $class) {
        expect(SchemaInspector::factTableProblems((new $class)->getTable()))->toBe([]);
    }
});
