<?php

declare(strict_types=1);

use App\Platform\Audit\Auditable;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Tests\Fixtures\Models\FixtureAudited;
use Tests\Fixtures\Models\FixtureParent;
use Tests\Support\ActsInSchool;
use Tests\Support\ModelWalker;

/**
 * The Master and Config tenant models under $roots that do not use Auditable.
 *
 * @param  array<string, string>  $roots
 * @return list<class-string<Model>>
 */
function unauditedMasterOrConfigModels(array $roots = ModelWalker::APP): array
{
    return array_values(array_filter(
        ModelWalker::tenantModels($roots),
        function (string $class): bool {
            $attributes = (new ReflectionClass($class))->getAttributes(Classified::class);
            $dataClass = isset($attributes[0]) ? $attributes[0]->newInstance()->class : null;

            return in_array($dataClass, [DataClass::Master, DataClass::Config], true)
                && ! in_array(Auditable::class, class_uses_recursive($class), true);
        },
    ));
}

/**
 * The Auditable tenant models of the app.
 *
 * @return list<class-string<Model>>
 */
function auditableModels(): array
{
    return array_values(array_filter(
        ModelWalker::tenantModels(),
        fn (string $class): bool => in_array(Auditable::class, class_uses_recursive($class), true),
    ));
}

/**
 * @param  class-string<Model>  $class
 */
function auditFactoryCreate(string $class): Model
{
    $factory = (new ReflectionMethod($class, 'factory'))->invoke(null);

    $model = $factory instanceof Factory ? $factory->create() : null;

    return $model instanceof Model ? $model : throw new LogicException("{$class} has no factory");
}

it('uses Auditable on every Master and Config model', function (): void {
    expect(unauditedMasterOrConfigModels())->toBe([]);
});

it('reports a Master model that skips Auditable (canary)', function (): void {
    $unaudited = unauditedMasterOrConfigModels(ModelWalker::FIXTURES);
    expect($unaudited)->toContain(FixtureParent::class);
    expect($unaudited)->not->toContain(FixtureAudited::class);
});

it('uses a morph-map alias, never a class name, in subject_type', function (): void {
    expect(auditableModels())->not->toBe([]);

    foreach (auditableModels() as $class) {
        $alias = array_search($class, Relation::morphMap(), true);

        expect($alias)->toBeString("{$class} has no morph-map alias")
            ->and($alias)->not->toContain('\\');

        // And what really lands in the log is that alias.
        ActsInSchool::as(twoSchools()[0]);
        $model = auditFactoryCreate($class);
        expect(AuditEvent::query()->where('subject_id', $model->getKey())->value('subject_type'))->toBe($alias);
    }
});

it('refuses to resolve a class name for a model with no alias (requireMorphMap)', function (): void {
    expect(fn () => (new FixtureParent)->getMorphClass())->toThrow(ClassMorphViolationException::class);
});
