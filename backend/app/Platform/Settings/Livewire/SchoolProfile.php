<?php

declare(strict_types=1);

namespace App\Platform\Settings\Livewire;

use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\PlatformSettings;
use App\Platform\Settings\Settings;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/settings/school`: the school's short name (receipts, reminder texts) and postal address, one line per line of
 * the box. Saved together through SaveSetting, so each change is audited. settings.school.manage, re-checked on
 * every write.
 */
#[Layout('ui::layouts.school')]
class SchoolProfile extends Component
{
    use HandlesFieldErrors, RequiresPermission, SettingsTabs;

    public string $shortName = '';

    /** The address, one line per line; blank lines are dropped. */
    public string $addressLines = '';

    public function mount(): void
    {
        $this->requirePermission(PermissionRegistry::SETTINGS_SCHOOL);

        $settings = app(Settings::class);
        $this->shortName = $settings->string(PlatformSettings::SHORT_NAME);
        $this->addressLines = implode("\n", $settings->list(PlatformSettings::ADDRESS_LINES));
    }

    public function save(): void
    {
        $this->requirePermission(PermissionRegistry::SETTINGS_SCHOOL);

        $shortName = trim($this->shortName);
        $lines = PlatformSettings::addressLines($this->addressLines);

        $saved = $this->attempt(
            fn () => app(SaveSetting::class)->many([PlatformSettings::SHORT_NAME => $shortName, PlatformSettings::ADDRESS_LINES => $lines]),
            fields: [PlatformSettings::SHORT_NAME => 'shortName', PlatformSettings::ADDRESS_LINES => 'addressLines'],
        );

        if ($saved) {
            $this->shortName = $shortName;
            $this->addressLines = implode("\n", $lines);
            $this->showSaved(__('settings.school.saved'));
        }
    }

    public function render(): View
    {
        return view('settings::livewire.school-profile', ['tabs' => $this->settingsTabs()])->title(__('settings.school.title'));
    }
}
