<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Platform\Database\GlobalTables;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use ReflectionClass;

/**
 * Discovers Eloquent models by reading the source tree, so a new model is covered the day it is added.
 */
final class ModelWalker
{
    /** @var array<string, string> */
    public const array APP = ['app' => 'App\\'];

    /** @var array<string, string> */
    public const array FIXTURES = ['tests/Fixtures/Models' => 'Tests\\Fixtures\\Models\\'];

    /**
     * Every concrete class under the roots that uses BelongsToSchool.
     *
     * @param  array<string, string>  $roots
     * @return list<class-string<Model>>
     */
    public static function tenantModels(array $roots = self::APP): array
    {
        return array_values(array_filter(
            self::models($roots),
            fn (string $class): bool => in_array(BelongsToSchool::class, class_uses_recursive($class), true),
        ));
    }

    /**
     * Models whose table is a tenant table (not in GlobalTables) but that do not use BelongsToSchool.
     *
     * @param  array<string, string>  $roots
     * @return list<class-string<Model>>
     */
    public static function unscopedModels(array $roots = self::APP): array
    {
        return array_values(array_filter(
            self::models($roots),
            fn (string $class): bool => ! in_array(BelongsToSchool::class, class_uses_recursive($class), true)
                && ! in_array((new $class)->getTable(), GlobalTables::ALL, true),
        ));
    }

    /**
     * Every concrete model under the roots, tenant or global.
     *
     * @param  array<string, string>  $roots
     * @return list<class-string<Model>>
     */
    public static function models(array $roots = self::APP): array
    {
        $models = [];

        foreach (ClassFinder::classes($roots) as $class) {
            $reflection = new ReflectionClass($class);

            if ($reflection->isSubclassOf(Model::class) && ! $reflection->isAbstract()) {
                $models[] = $class;
            }
        }

        /** @var list<class-string<Model>> $models */
        return $models;
    }
}
