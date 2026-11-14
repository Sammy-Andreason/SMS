<?php

declare(strict_types=1);

namespace App\Platform\Settings;

use App\Platform\Modules\ModuleList;
use LogicException;

/**
 * Every registered setting: the Platform's own and every manifest's, keyed by setting key. A key registered twice
 * is refused. A singleton (AppServiceProvider), built from the ModuleList.
 */
final readonly class SettingDefinitions
{
    /** @var array<string, SettingDefinition> */
    private array $definitions;

    public function __construct(ModuleList $modules)
    {
        $definitions = [];
        foreach (PlatformSettings::definitions() as $definition) {
            $definitions[$definition->key] = $definition;
        }

        foreach ($modules->all as $manifest) {
            foreach ($manifest->settings as $key => $definition) {
                if (isset($definitions[$key])) {
                    throw new LogicException("The setting [{$key}] is registered twice (again by [{$manifest->key}]).");
                }
                $definitions[$key] = $definition;
            }
        }

        $this->definitions = $definitions;
    }

    public function get(string $key): SettingDefinition
    {
        return $this->definitions[$key] ?? throw UnregisteredSetting::key($key);
    }
}
