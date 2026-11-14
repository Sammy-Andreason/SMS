<?php

declare(strict_types=1);

namespace App\Platform\Settings;

use App\Platform\Modules\ModuleManifest;
use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Tenancy\CurrentSchool;
use LogicException;

/**
 * Which modules are on in the current school (ARCHITECTURE "Module switches"). A module with no `switch` (every
 * core module) is always on; a switchable one is on while its school_modules row has enabled_at set. A school's
 * rows are read once per request and remembered per school; every write to school_modules forgets them
 * (SchoolModule's saved event). Scoped in the container (AppServiceProvider), built from the manifests. Switches
 * change only through SwitchModule.
 */
final class SchoolModules
{
    /** @var array<string, ModuleManifest> */
    private readonly array $manifests;

    /** @var array<string, array<string, SchoolModule>> school id => module key => row */
    private array $rows = [];

    /**
     * @param  list<ModuleManifest>  $manifests
     */
    public function __construct(array $manifests, private readonly CurrentSchool $current)
    {
        $byKey = [];
        foreach ($manifests as $manifest) {
            $byKey[$manifest->key] = $manifest;
        }

        foreach ($byKey as $manifest) {
            foreach ($manifest->switch['requires'] ?? [] as $required) {
                if (! isset($byKey[$required])) {
                    throw new LogicException("Module [{$manifest->key}] requires [{$required}], which is not a module.");
                }
            }
        }

        $this->manifests = $byKey;
    }

    /** @return list<ModuleManifest> every module, in module order */
    public function manifests(): array
    {
        return array_values($this->manifests);
    }

    /** @return list<ModuleManifest> the modules a school switches, in module order */
    public function switchable(): array
    {
        return array_values(array_filter($this->manifests, fn (ModuleManifest $manifest): bool => $manifest->isSwitchable()));
    }

    /** The manifest of $moduleKey, or null when no module has that key. */
    public function manifest(string $moduleKey): ?ModuleManifest
    {
        return $this->manifests[$moduleKey] ?? null;
    }

    /** Whether $moduleKey is on in the current school. An unknown key is a programming error, so it throws. */
    public function isOn(string $moduleKey): bool
    {
        $manifest = $this->manifest($moduleKey) ?? throw new LogicException("No module is named [{$moduleKey}].");

        return ! $manifest->isSwitchable() || $this->row($moduleKey)?->enabled_at !== null;
    }

    /**
     * The modules on in the current school, always-on ones included, in module order.
     *
     * @return list<string>
     */
    public function enabled(): array
    {
        return array_values(array_filter(array_keys($this->manifests), $this->isOn(...)));
    }

    /** The current school's row for $moduleKey: null if never switched on. */
    public function row(string $moduleKey): ?SchoolModule
    {
        $school = $this->current->require();

        if (! isset($this->rows[$school->id])) {
            $this->rows[$school->id] = [];
            foreach (SchoolModule::query()->get() as $row) {
                $this->rows[$school->id][$row->module_key] = $row;
            }
        }

        return $this->rows[$school->id][$moduleKey] ?? null;
    }

    /** Forgets every remembered row (after any write to school_modules). */
    public function forget(): void
    {
        $this->rows = [];
    }
}
