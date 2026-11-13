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
        $files = glob(app_path('Modules/*/module.php'));

        if ($files === false) {
            return [];
        }

        sort($files);

        $manifests = [];
        foreach ($files as $file) {
            $data = require $file;

            if (! is_array($data)) {
                throw new InvalidArgumentException("[{$file}] must return an array.");
            }

            $manifests[] = ModuleManifest::fromArray($data);
        }

        return $manifests;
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
        $files = glob(app_path('Modules/*/module.php'));
        $files = $files === false ? [] : $files;
        sort($files);

        $paths = [];
        foreach ($files as $file) {
            $path = realpath(dirname($file).'/Database/Migrations');

            if ($path !== false && is_dir($path)) {
                $paths[] = $path;
            }
        }

        return $paths;
    }
}
