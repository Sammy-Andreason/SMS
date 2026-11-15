<?php

declare(strict_types=1);

namespace App\Platform\Approvals;

use Illuminate\Database\Eloquent\Model;
use ReflectionClass;

/**
 * Every Eloquent model implementing Approvable, found by reading the `Models` directories of the Platform areas
 * and the modules, so a new approvable type is in the approvals guard rail and the approvals screens the day it
 * is added. Platform imports no module: it reads paths only.
 */
final class ApprovalRegistry
{
    /** @var list<class-string<Approvable>>|null */
    private static ?array $found = null;

    /**
     * @param  array<string, string>|null  $roots  backend-relative directory => namespace prefix (with trailing
     *                                             backslash); null reads app/Platform/X/Models and app/Modules/X/Models
     * @return list<class-string<Approvable>>
     */
    public static function models(?array $roots = null): array
    {
        if ($roots === null) {
            return self::$found ??= self::find(self::appRoots());
        }

        return self::find($roots);
    }

    /**
     * @return array<string, string>
     */
    private static function appRoots(): array
    {
        $roots = [];

        foreach (['Platform', 'Modules'] as $area) {
            foreach (glob(self::base()."/app/{$area}/*/Models", GLOB_ONLYDIR) ?: [] as $directory) {
                $relative = substr($directory, strlen(self::base()) + 1);
                $roots[$relative] = 'App\\'.str_replace('/', '\\', substr($relative, strlen('app/'))).'\\';
            }
        }

        return $roots;
    }

    /**
     * @param  array<string, string>  $roots
     * @return list<class-string<Approvable>>
     */
    private static function find(array $roots): array
    {
        $models = [];

        foreach ($roots as $directory => $namespace) {
            foreach (glob(self::base()."/{$directory}/*.php") ?: [] as $file) {
                $class = $namespace.basename($file, '.php');

                if (! class_exists($class)) {
                    continue;
                }

                $reflection = new ReflectionClass($class);

                if ($reflection->isSubclassOf(Model::class) && $reflection->implementsInterface(Approvable::class) && ! $reflection->isAbstract()) {
                    $models[] = $class;
                }
            }
        }

        sort($models);

        /** @var list<class-string<Approvable>> $models */
        return $models;
    }

    /** The backend directory, without the container, so a test dataset can be built before the app boots. */
    private static function base(): string
    {
        return dirname(__DIR__, 3);
    }
}
