<?php

declare(strict_types=1);

namespace App\Platform\Settings\Livewire;

use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Tenancy\CurrentSchool;
use Livewire\Component;

/**
 * For a settings screen (with RequiresPermission): its tabs, each one the user may open, as the `settings::tabs`
 * partial shows them.
 *
 * @phpstan-require-extends Component
 */
trait SettingsTabs
{
    /**
     * @return array<string, array{label: string, url: string}> tab => label and URL
     */
    protected function settingsTabs(): array
    {
        $school = app(CurrentSchool::class)->require();
        $tabs = [];

        foreach (['school' => [SchoolProfile::PERMISSION, 'settings.tabs.school'], 'modules' => [SwitchModule::PERMISSION, 'settings.tabs.modules']] as $tab => [$permission, $label]) {
            if ($this->may($permission)) {
                $tabs[$tab] = ['label' => (string) __($label), 'url' => route('platform.settings.'.$tab, ['school' => $school])];
            }
        }

        return $tabs;
    }
}
