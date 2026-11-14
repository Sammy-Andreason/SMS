<?php

declare(strict_types=1);

namespace App\Platform\Modules;

use LogicException;

/**
 * The application's modules, read once (a singleton in AppServiceProvider, from ModuleRegistry; a test binds one
 * with fixture manifests added). PermissionRegistry, Navigation, SettingDefinitions and SchoolModules are built
 * from it. A module whose switch requires a module that does not exist is refused.
 */
final readonly class ModuleList
{
    /** @var array<string, ModuleManifest> */
    private array $byKey;

    /**
     * @param  list<ModuleManifest>  $all  in module order
     */
    public function __construct(public array $all)
    {
        $byKey = [];
        foreach ($all as $manifest) {
            $byKey[$manifest->key] = $manifest;
        }

        foreach ($all as $manifest) {
            foreach ($manifest->switch->requires ?? [] as $required) {
                if (! isset($byKey[$required])) {
                    throw new LogicException("Module [{$manifest->key}] requires [{$required}], which is not a module.");
                }
            }
        }

        $this->byKey = $byKey;
    }

    public function manifest(string $key): ?ModuleManifest
    {
        return $this->byKey[$key] ?? null;
    }

    /** @return list<ModuleManifest> the modules a school switches, in module order */
    public function switchable(): array
    {
        return array_values(array_filter($this->all, fn (ModuleManifest $manifest): bool => $manifest->isSwitchable()));
    }

    /**
     * Each module's routes file of that name (`web.php`, `api_v1.php`) under its `Routes/`, keyed by module key, in
     * module order. The route files load each one tagged with its module (route metadata `module`), so the
     * route-authorisation walker knows which routes are a switchable module's.
     *
     * @return array<string, string> module key => absolute path
     */
    public function routeFiles(string $name): array
    {
        $files = [];
        foreach ($this->all as $manifest) {
            $path = $manifest->path.'/Routes/'.$name;

            if ($manifest->path !== '' && is_file($path)) {
                $files[$manifest->key] = $path;
            }
        }

        return $files;
    }

    /**
     * The `Database/Migrations` directory of every module that has one, in module order. The Platform registers
     * them with the migrator (AppServiceProvider), so `php artisan migrate` and `composer test` run the same files
     * and a module registers nothing itself.
     *
     * @return list<string> absolute paths
     */
    public function migrationPaths(): array
    {
        $paths = [];
        foreach ($this->all as $manifest) {
            $path = $manifest->path === '' ? false : realpath($manifest->path.'/Database/Migrations');

            if ($path !== false && is_dir($path)) {
                $paths[] = $path;
            }
        }

        return $paths;
    }
}
