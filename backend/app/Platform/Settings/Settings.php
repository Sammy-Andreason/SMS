<?php

declare(strict_types=1);

namespace App\Platform\Settings;

use App\Platform\Modules\ModuleManifest;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Reads the current school's settings (ARCHITECTURE "Plain settings"): the saved value, or the registered default
 * while none is saved. Only registered keys can be read; any other throws UnregisteredSetting. A school's values
 * are loaded once per request (one query) and remembered per school; every write to school_settings forgets them
 * (SchoolSetting's saved event), so a read after SaveSetting sees the new value. Scoped in the container
 * (AppServiceProvider), built from PlatformSettings and every manifest's `settings`. Writes go through SaveSetting.
 */
final class Settings
{
    /** @var array<string, array<string, mixed>> school id => key => saved value */
    private array $values = [];

    /**
     * @param  array<string, SettingDefinition>  $definitions
     */
    public function __construct(private readonly array $definitions, private readonly CurrentSchool $current) {}

    /**
     * The Platform's own settings and every manifest's, keyed by setting key. A key registered twice is refused.
     *
     * @param  list<ModuleManifest>  $manifests
     * @return array<string, SettingDefinition>
     */
    public static function definitionsFrom(array $manifests): array
    {
        $definitions = [];
        foreach (PlatformSettings::definitions() as $key => $data) {
            $definitions[$key] = SettingDefinition::fromArray($key, $data);
        }

        foreach ($manifests as $manifest) {
            foreach ($manifest->settings as $key => $definition) {
                if (isset($definitions[$key])) {
                    throw new LogicException("The setting [{$key}] is registered twice (again by [{$manifest->key}]).");
                }
                $definitions[$key] = $definition;
            }
        }

        return $definitions;
    }

    public function definition(string $key): SettingDefinition
    {
        return $this->definitions[$key] ?? throw UnregisteredSetting::key($key);
    }

    /** The saved value, or the default. A saved value that no longer fits its definition reads as the default. */
    public function get(string $key): mixed
    {
        $definition = $this->definition($key);
        $school = $this->current->require();

        $this->values[$school->id] ??= SchoolSetting::query()->get()
            ->mapWithKeys(fn (SchoolSetting $setting): array => [$setting->key => $setting->value])
            ->all();

        $values = $this->values[$school->id];

        return array_key_exists($key, $values) && $definition->accepts($values[$key]) ? $values[$key] : $definition->defaultFor($school);
    }

    public function int(string $key): int
    {
        $value = $this->typed($key, SettingType::Int);

        return is_int($value) ? $value : throw self::wrongType($key);
    }

    public function bool(string $key): bool
    {
        $value = $this->typed($key, SettingType::Bool);

        return is_bool($value) ? $value : throw self::wrongType($key);
    }

    public function string(string $key): string
    {
        $value = $this->typed($key, SettingType::String);

        return is_string($value) ? $value : throw self::wrongType($key);
    }

    public function date(string $key): CarbonImmutable
    {
        $value = $this->typed($key, SettingType::Date);

        return is_string($value) ? CarbonImmutable::createFromFormat('!Y-m-d', $value) ?: throw self::wrongType($key) : throw self::wrongType($key);
    }

    /** Chhetrum. (A2 makes this a Money.) */
    public function money(string $key): int
    {
        $value = $this->typed($key, SettingType::Money);

        return is_int($value) ? $value : throw self::wrongType($key);
    }

    /** Forgets every remembered value (after any write to school_settings). */
    public function forget(): void
    {
        $this->values = [];
    }

    private function typed(string $key, SettingType $type): mixed
    {
        if ($this->definition($key)->type !== $type) {
            throw new LogicException("The setting [{$key}] is a {$this->definition($key)->type->value}, not a {$type->value}.");
        }

        return $this->get($key);
    }

    private static function wrongType(string $key): LogicException
    {
        return new LogicException("The setting [{$key}] did not read as its type.");
    }
}
