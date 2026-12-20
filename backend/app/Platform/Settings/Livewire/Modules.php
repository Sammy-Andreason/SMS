<?php

declare(strict_types=1);

namespace App\Platform\Settings\Livewire;

use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Modules\ModuleList;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\RouteAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/settings/modules`: the school admin switches each switchable module on or off, through SwitchModule (which
 * refuses a module whose requirements are off, one not ready, and one another module still needs; the refusal
 * shows above the list). settings.modules.manage, re-checked on every write.
 *
 * A module refused because its first setup is not done (its readiness check) is set up on its start page, by whoever
 * holds its setup permission, often not the school admin (full test walk 1 M4, walk 2 Major 7). Under the refusal the
 * screen then links that page when the viewer may open it, and otherwise names the school's roles that can do it
 * (or says none can yet), never a page the reader cannot open.
 */
#[Layout('ui::layouts.school')]
class Modules extends Component
{
    use HandlesFieldErrors, RequiresPermission, SettingsTabs;

    /** The refusals that are not about a module's own setup: nothing to say of who sets it up. */
    private const array NOT_ABOUT_SETUP = ['settings.module.requires', 'settings.module.not_switchable'];

    /** @var array{text: string, url: string|null}|null what to do about the last refused switch-on, shown under it */
    #[Locked]
    public ?array $setupHelp = null;

    public function mount(): void
    {
        $this->requirePermission(PermissionRegistry::SETTINGS_MODULES);
    }

    public function switch(string $module, bool $on): void
    {
        $this->requirePermission(PermissionRegistry::SETTINGS_MODULES);

        $this->setupHelp = null;
        if ($this->attempt(fn () => app(SwitchModule::class)->handle($module, $on))) {
            $this->showSaved(__($on ? 'settings.modules.switched_on' : 'settings.modules.switched_off'));
        } elseif ($on && ! in_array($this->refusedKey, self::NOT_ABOUT_SETUP, true)) {
            $this->setupHelp = $this->setupHelpFor($module);
        }
    }

    /**
     * Who sets $module up the first time: the link to its start page for a viewer who may open it; else the school's
     * roles holding its setup permission, by name, or that no role does yet. Null for a module with no start page.
     *
     * @return array{text: string, url: string|null}|null
     */
    private function setupHelpFor(string $module): ?array
    {
        $switch = app(ModuleList::class)->manifest($module)?->switch;
        if ($switch === null || $switch->startRoute === null || $switch->setupPermission === null) {
            return null;
        }
        if (app(RouteAccess::class)->mayOpen($switch->startRoute)) {
            return ['text' => (string) __('settings.modules.open_start'), 'url' => route($switch->startRoute, ['school' => app(CurrentSchool::class)->require()])];
        }
        $permission = $switch->setupPermission;
        $roles = SchoolRole::query()->whereHas('permissions', fn (Builder $granted) => $granted->where('permission', $permission)->where('granted', true))
            ->get()->sort(SchoolRoles::compare(...))->map(fn (SchoolRole $role): string => $role->name)->all();

        return ['text' => $roles === []
            ? (string) __('settings.modules.done_by_nobody', ['permission' => (string) __("permission.{$permission}")])
            : (string) __('settings.modules.done_by', ['roles' => implode(', ', $roles)]), 'url' => null];
    }

    public function render(): View
    {
        $modules = app(SchoolModules::class);
        // Each module's name is `modules.<key>.name` in the language file (the module adds it with its manifest).
        $name = fn (string $key): string => (string) __("modules.{$key}.name");
        $rows = [];
        foreach (app(ModuleList::class)->switchable() as $manifest) {
            $rows[] = [
                'key' => $manifest->key,
                'name' => $name($manifest->key),
                'on' => $modules->isOn($manifest->key),
                'requires' => implode(', ', array_map($name, $manifest->switch->requires ?? [])),
            ];
        }

        return view('settings::livewire.modules', ['modules' => $rows, 'tabs' => $this->settingsTabs()])->title(__('settings.modules.title'));
    }
}
