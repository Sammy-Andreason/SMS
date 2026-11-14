<?php

declare(strict_types=1);

namespace App\Platform\Settings\Livewire;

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
 * the box. Saved through SaveSetting, so each change is audited. settings.school.manage, re-checked on every write.
 */
#[Layout('ui::layouts.school')]
class SchoolProfile extends Component
{
    use HandlesFieldErrors, RequiresPermission, SettingsTabs;

    public const string PERMISSION = 'settings.school.manage';

    public string $shortName = '';

    /** The address, one line per line; blank lines are dropped. */
    public string $addressLines = '';

    public function mount(): void
    {
        $this->requirePermission(self::PERMISSION);

        $settings = app(Settings::class);
        $this->shortName = $settings->string(PlatformSettings::SHORT_NAME);
        $lines = $settings->get(PlatformSettings::ADDRESS_LINES);
        $this->addressLines = is_array($lines) ? implode("\n", array_filter($lines, is_string(...))) : '';
    }

    public function save(): void
    {
        $this->requirePermission(self::PERMISSION);

        $shortName = trim($this->shortName);
        $lines = array_values(array_filter(array_map(trim(...), preg_split('/\R/', $this->addressLines) ?: []), fn (string $line): bool => $line !== ''));

        $saved = $this->handleFieldErrors(function () use ($shortName, $lines): bool {
            $save = app(SaveSetting::class);
            $save->handle(PlatformSettings::SHORT_NAME, $shortName);
            $save->handle(PlatformSettings::ADDRESS_LINES, $lines);

            return true;
        }, fields: [PlatformSettings::SHORT_NAME => 'shortName', PlatformSettings::ADDRESS_LINES => 'addressLines']);

        if ($saved === true) {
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
