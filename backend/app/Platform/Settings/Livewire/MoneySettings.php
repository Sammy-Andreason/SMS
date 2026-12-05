<?php

declare(strict_types=1);

namespace App\Platform\Settings\Livewire;

use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Http\FieldError;
use App\Platform\Modules\ModuleList;
use App\Platform\Money\InvalidAmount;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\SchoolModules;
use App\Platform\Settings\SettingDefinition;
use App\Platform\Settings\Settings;
use App\Platform\Settings\SettingType;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/settings/money`: the money settings (design 6.1, settings.money.manage: the principal's and the school admin's,
 * never the accountant's, D33), grouped by module, for the modules that are on: every registered setting whose only
 * permission is settings.money.manage (a bill's approval limit, the petty cash float, the document number formats,
 * whether manual journals need approval). A setting that another permission may also save (the overdue reminders,
 * also fees.reminder.manage's) belongs to that module's own screen, whose Action checks more than the setting's
 * rules, and is not shown here. Saved together through SaveSetting::many, so each change is checked, audited under
 * the signed-in user, and all or nothing; only the settings whose value changed are sent. A list setting has no field
 * here.
 *
 * Each field is `values.<key with dots as underscores>`; a money one is typed in ngultrum, an int as digits.
 */
#[Layout('ui::layouts.school')]
class MoneySettings extends Component
{
    use HandlesFieldErrors, RequiresPermission, SettingsTabs;

    /** @var array<string, string|bool> field => value as the form holds it */
    public array $values = [];

    public function mount(): void
    {
        $this->requirePermission(PermissionRegistry::SETTINGS_MONEY);

        $settings = app(Settings::class);
        foreach ($this->definitions() as $definition) {
            $this->values[self::field($definition->key)] = match ($definition->type) {
                SettingType::Bool => $settings->bool($definition->key),
                SettingType::Money => $settings->money($definition->key)->formatShort(),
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
            $fields[$definition->key] = 'values.'.self::field($definition->key);
        }

        $saved = $this->attempt(function () use ($definitions): void {
            // Only what differs from the value in force: a first save of an untouched field would otherwise store
            // its default under this user's name, and the bills' second guard (plan M9) reads who last changed the
            // approval limit from that trail.
            $settings = app(Settings::class);
            $changed = [];
            foreach ($definitions as $definition) {
                $value = $this->typed($definition);
                if ($value !== $settings->fresh($definition->key)->get($definition->key)) {
                    $changed[$definition->key] = $value;
                }
            }
            if ($changed !== []) {
                app(SaveSetting::class)->many($changed);
            }
        }, fields: $fields);

        if ($saved) {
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
                ], $definitions),
            ];
        }

        return view('settings::livewire.money-settings', ['groups' => $groups, 'tabs' => $this->settingsTabs()])->title(__('settings.money.title'));
    }

    /**
     * The settings shown, by module key, in module order: settings.money.manage's alone, of a type with a field, of a
     * module that is on.
     *
     * @return array<string, list<SettingDefinition>>
     */
    private function byModule(): array
    {
        $modules = app(SchoolModules::class);
        $groups = [];
        foreach (app(ModuleList::class)->all as $manifest) {
            if (! $modules->isOn($manifest->key)) {
                continue;
            }
            foreach ($manifest->settings as $definition) {
                if ($definition->permissions === [PermissionRegistry::SETTINGS_MONEY] && $definition->type !== SettingType::List) {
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
            SettingType::Money => self::money($definition->key, $value),
            SettingType::Int => is_string($value) && preg_match('/^\d{1,9}$/', trim($value)) === 1 ? (int) trim($value) : $value,
            default => is_string($value) ? trim($value) : $value,
        };
    }

    /** Chhetrum from ngultrum as typed, or the setting's refusal (`ui.money.invalid`). */
    private static function money(string $key, mixed $typed): int
    {
        try {
            return Money::parse(is_string($typed) ? trim($typed) : '')->chhetrum;
        } catch (InvalidAmount) {
            throw new FieldError($key, 'ui.money.invalid');
        }
    }

    /** The form field of a setting: its key with the dots as underscores (a dot would nest the array). */
    private static function field(string $key): string
    {
        return str_replace('.', '_', $key);
    }
}
