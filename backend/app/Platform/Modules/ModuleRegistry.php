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
}
