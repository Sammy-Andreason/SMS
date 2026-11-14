<?php

declare(strict_types=1);

namespace App\Platform\Modules;

use InvalidArgumentException;

/**
 * Discovers modules by loading the `module.php` of every directory under `app/Modules`.
 */
final class ModuleRegistry
{
    /**
     * @return list<ModuleManifest>
     */
    public static function all(): array
    {
        $manifests = [];
        foreach (self::manifestFiles() as $file) {
            $data = require $file;

            if (! is_array($data)) {
                throw new InvalidArgumentException("[{$file}] must return an array.");
            }

            $manifests[] = ModuleManifest::fromArray($data);
        }

        return $manifests;
    }

    /**
     * Each module's routes file of that name (`web.php`, `api_v1.php`) under its `Routes/`, keyed by module key, in
     * module order. The route files load each one tagged with its module (route metadata `module`), so the
     * route-authorisation walker knows which routes are a switchable module's.
     *
     * @return array<string, string> module key => absolute path
     */
    public static function routeFiles(string $name): array
    {
        $files = [];
        $manifestFiles = self::manifestFiles();
        foreach (self::all() as $index => $manifest) {
            $path = dirname($manifestFiles[$index]).'/Routes/'.$name;

            if (is_file($path)) {
                $files[$manifest->key] = $path;
            }
        }

        return $files;
    }

    /**
     * @return list<string>
     */
    private static function manifestFiles(): array
    {
        $files = glob(app_path('Modules/*/module.php'));
        $files = $files === false ? [] : $files;
        sort($files);

        return $files;
    }

    /**
     * The `Database/Migrations` directory of every module that has one, in module order. The Platform registers
     * them with the migrator (AppServiceProvider), so `php artisan migrate` and `composer test` run the same
     * files and a module registers nothing itself.
     *
     * @return list<string> absolute paths
     */
    public static function migrationPaths(): array
    {
        $paths = [];
        foreach (self::manifestFiles() as $file) {
            $path = realpath(dirname($file).'/Database/Migrations');

            if ($path !== false && is_dir($path)) {
                $paths[] = $path;
            }
        }

        return $paths;
    }
}
