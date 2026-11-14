<?php

declare(strict_types=1);

namespace App\Platform\Modules;

use InvalidArgumentException;

/**
 * Discovers modules by loading the `module.php` of every directory under `app/Modules`, in directory order. The
 * application reads them once, through the ModuleList singleton (AppServiceProvider).
 */
final class ModuleRegistry
{
    /**
     * @return list<ModuleManifest>
     */
    public static function all(): array
    {
        $files = glob(app_path('Modules/*/module.php'));
        $files = $files === false ? [] : $files;
        sort($files);

        $manifests = [];
        foreach ($files as $file) {
            $data = require $file;

            if (! is_array($data)) {
                throw new InvalidArgumentException("[{$file}] must return an array.");
            }

            $manifests[] = ModuleManifest::fromArray($data, dirname($file));
        }

        return $manifests;
    }

    /**
     * The `Database/Migrations` directory of every module that has one, in module order (ModuleList::migrationPaths).
     *
     * @return list<string> absolute paths
     */
    public static function migrationPaths(): array
    {
        return (new ModuleList(self::all()))->migrationPaths();
    }
}
