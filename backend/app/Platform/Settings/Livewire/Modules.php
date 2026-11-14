<?php

declare(strict_types=1);

namespace App\Platform\Settings\Livewire;

use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Settings\SchoolModules;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/settings/modules`: the school admin switches each switchable module on or off, through SwitchModule (which
 * refuses a module whose requirements are off, one not ready, and one another module still needs; the refusal
 * shows above the list). settings.modules.manage, re-checked on every write.
 */
#[Layout('ui::layouts.school')]
class Modules extends Component
{
    use HandlesFieldErrors, RequiresPermission, SettingsTabs;

    public function mount(): void
    {
        $this->requirePermission(SwitchModule::PERMISSION);
    }

    public function switch(string $module, bool $on): void
    {
        $this->requirePermission(SwitchModule::PERMISSION);

        $switched = $this->handleFieldErrors(function () use ($module, $on): bool {
            app(SwitchModule::class)->handle($module, $on);

            return true;
        });

        if ($switched === true) {
            $this->showSaved(__($on ? 'settings.modules.switched_on' : 'settings.modules.switched_off'));
        }
    }

    public function render(): View
    {
        $modules = app(SchoolModules::class);
        // Each module's name is `modules.<key>.name` in the language file (the module adds it with its manifest).
        $name = fn (string $key): string => (string) __("modules.{$key}.name");
        $rows = [];
        foreach ($modules->switchable() as $manifest) {
            $rows[] = [
                'key' => $manifest->key,
                'name' => $name($manifest->key),
                'on' => $modules->isOn($manifest->key),
                'requires' => implode(', ', array_map($name, $manifest->switch['requires'] ?? [])),
            ];
        }

        return view('settings::livewire.modules', ['modules' => $rows, 'tabs' => $this->settingsTabs()])->title(__('settings.modules.title'));
    }
}
