<?php

declare(strict_types=1);

namespace App\Platform\Settings\Livewire;

use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Modules\ModuleList;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\SchoolModules;
use App\Platform\Settings\SettingDefinition;
use App\Platform\Settings\Settings;
use App\Platform\Settings\SettingsLinks;
use App\Platform\Settings\SettingType;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/settings/money`: the money settings (design 6.1, settings.money.manage: the principal's and the school admin's,
 * never the accountant's, D33), grouped by module, for the modules that are on: every registered setting whose only
 * permission is settings.money.manage (a bill's approval limit, the petty cash float, the document number formats,
 * whether manual journals need approval). A setting that another permission may also save (the overdue reminders,
 * also fees.reminder.manage's) belongs to that module's own screen, whose Action checks more than the setting's
 * rules, and is not shown here: the page links it instead (SettingsLinks, manifest `settingsLinks`). Saved together through SaveSetting::many, so each change is checked, audited under
 * the signed-in user, and all or nothing; only the settings the person changed from what the page loaded are sent. A
 * list or a date setting has no field here (none is settings.money.manage's alone).
 *
 * Each field is `values.<key with dots as underscores>`; a money one is typed in ngultrum, an int as digits. A nullable
 * money setting (the principal's limit of bills) shows blank, "Not set", while it is not set, and is saved as null
 * when emptied; the module's own setting guard decides whether that clear is allowed (SaveSetting).
 */
#[Layout('ui::layouts.school')]
class MoneySettings extends Component
{
    use HandlesFieldErrors, RequiresPermission, SettingsTabs;

    /** @var array<string, string|bool> field => value as the form holds it */
    public array $values = [];

    /**
     * Each setting's value when the page loaded (or last saved), typed as stored: a save sends only the settings the
     * person changed from these, so a form left open never writes back over another holder's later change (review I3).
     *
     * @var array<string, mixed> field => value
     */
    #[Locked]
    public array $loaded = [];

    public function mount(): void
    {
        $this->requirePermission(PermissionRegistry::SETTINGS_MONEY);
        $this->load();
    }

    /**
     * Every field from the values in force, and $loaded from the same: on mount, and after a save, so the form then
     * shows another holder's change made while it was open (Phase E review, end of plan).
     */
    private function load(): void
    {
        $settings = app(Settings::class);
        foreach ($this->definitions() as $definition) {
            $this->loaded[self::field($definition->key)] = $settings->get($definition->key);
            $this->values[self::field($definition->key)] = match ($definition->type) {
                SettingType::Bool => $settings->bool($definition->key),
                SettingType::Money => $settings->moneyOrNull($definition->key)?->formatShort() ?? '',
                SettingType::Int => (string) $settings->int($definition->key),
                default => $settings->string($definition->key),
            };
        }
    }

    public function save(): void
    {
        $this->requirePermission(PermissionRegistry::SETTINGS_MONEY);

        $definitions = $this->definitions();
        $fields = [];
        foreach ($definitions as $definition) {
            // A setting's refusal (SaveSetting) names its key; a money field's own (money()) names the field.
            $field = 'values.'.self::field($definition->key);
            $fields[$definition->key] = $field;
            $fields[$field] = $field;
        }

        $changed = [];
        $saved = $this->attempt(function () use ($definitions, &$changed): void {
            // Only what the person changed from what the page loaded: an untouched field is never written, so a form
            // left open does not undo another holder's change, nor store a default under this user's name (the
            // bills' second guard, plan M9, reads who last changed the approval limit from that trail).
            foreach ($definitions as $definition) {
                $value = $this->typed($definition);
                if ($value !== ($this->loaded[self::field($definition->key)] ?? null)) {
                    $changed[$definition->key] = $value;
                }
            }
            if ($changed !== []) {
                app(SaveSetting::class)->many($changed);
            }
        }, fields: $fields);

        if ($saved) {
            $this->load();
            $this->showSaved(__('settings.money.saved'));
        }
    }

    public function render(): View
    {
        $groups = [];
        foreach ($this->byModule() as $module => $definitions) {
            $groups[] = [
                'name' => (string) __("modules.{$module}.name"),
                'fields' => array_map(fn (SettingDefinition $definition): array => [
                    'name' => 'values.'.self::field($definition->key),
                    'type' => $definition->type->value,
                    'label' => (string) __("settings.money.label.{$definition->key}"),
                    'nullable' => $definition->nullable,
                ], $definitions),
            ];
        }

        return view('settings::livewire.money-settings', ['groups' => $groups, 'links' => app(SettingsLinks::class)->all(), 'tabs' => $this->settingsTabs()])->title(__('settings.money.title'));
    }

    /** @var array<string, list<SettingDefinition>>|null byModule(), once per request */
    private ?array $byModule = null;

    /**
     * The settings shown, by module key, in module order: settings.money.manage's alone, of a type with a field (not a
     * list nor a date), of a module that is on. Read once per request.
     *
     * @return array<string, list<SettingDefinition>>
     */
    private function byModule(): array
    {
        return $this->byModule ??= $this->readByModule();
    }

    /** @return array<string, list<SettingDefinition>> */
    private function readByModule(): array
    {
        $modules = app(SchoolModules::class);
        $groups = [];
        foreach (app(ModuleList::class)->all as $manifest) {
            if (! $modules->isOn($manifest->key)) {
                continue;
            }
            foreach ($manifest->settings as $definition) {
                // A nullable setting has a field only as money (blank is "not set": the principal's limit of bills,
                // pilot plan B1.2); a nullable bool, int or string would have no way to say it.
                if ($definition->permissions === [PermissionRegistry::SETTINGS_MONEY] && ($definition->type === SettingType::Money || (! $definition->nullable && ! in_array($definition->type, [SettingType::List, SettingType::Date], true)))) {
                    $groups[$manifest->key][] = $definition;
                }
            }
        }

        return $groups;
    }

    /** @return list<SettingDefinition> */
    private function definitions(): array
    {
        return array_merge(...array_values($this->byModule()));
    }

    /** The value to save for $definition, of its type exactly, from what the form holds. */
    private function typed(SettingDefinition $definition): mixed
    {
        $value = $this->values[self::field($definition->key)] ?? null;

        return match ($definition->type) {
            SettingType::Bool => $value === true,
            SettingType::Money => $definition->nullable
                ? $this->moneyOrNull('values.'.self::field($definition->key))?->chhetrum
                : $this->money('values.'.self::field($definition->key))->chhetrum,
            SettingType::Int => is_string($value) && preg_match('/^\d{1,9}$/', trim($value)) === 1 ? (int) trim($value) : $value,
            default => is_string($value) ? trim($value) : $value,
        };
    }

    /** The form field of a setting: its key with the dots as underscores (a dot would nest the array). */
    private static function field(string $key): string
    {
        return str_replace('.', '_', $key);
    }
}
