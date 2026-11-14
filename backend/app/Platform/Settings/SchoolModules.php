<?php

declare(strict_types=1);

namespace App\Platform\Settings;

use App\Platform\Modules\ModuleList;
use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Tenancy\CurrentSchool;
use LogicException;

/**
 * Which modules are on in the current school (ARCHITECTURE "Module switches"). A module with no `switch` is always
 * on; a switchable one is on while its school_modules row has enabled_at set. Rows are remembered per school for
 * the request (scoped); a write to school_modules forgets them. Switches change only through SwitchModule.
 */
final class SchoolModules implements RequestMemo
{
    /** @var array<string, array<string, SchoolModule>> school id => module key => row */
    private array $rows = [];

    public function __construct(private readonly ModuleList $modules, private readonly CurrentSchool $current) {}

    /** An unknown key is a programming error, so it throws. */
    public function isOn(string $moduleKey): bool
    {
        $manifest = $this->modules->manifest($moduleKey) ?? throw new LogicException("No module is named [{$moduleKey}].");

        return ! $manifest->isSwitchable() || $this->row($moduleKey)?->enabled_at !== null;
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
