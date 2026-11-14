<?php

declare(strict_types=1);

namespace App\Platform\Modules;

use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Settings\Contracts\ModuleReadiness;
use App\Platform\Settings\SettingDefinition;
use InvalidArgumentException;

/**
 * What a module declares about itself in its `module.php`.
 *
 * The platform never imports from `Modules\`: the provider is carried here as a
 * class-name string and only resolved by the container.
 *
 * `switch` is null for a module that is always on (every core module, and a feature module that declares none). A
 * switchable feature module declares `switch`: the modules it `requires` on before it may be switched on, the
 * module's own `setupPermission` that may switch it on the first time (ruling R2), a `readiness` check, and the
 * `startRoute` that switches it on (the one route of the module without `module:`). See SwitchModule.
 *
 * @phpstan-type ModuleSwitch array{requires: list<string>, setupPermission: string|null, readiness: class-string<ModuleReadiness>|null, startRoute: string|null}
 */
final readonly class ModuleManifest
{
    public const string TIER_CORE = 'core';

    public const string TIER_FEATURE = 'feature';

    /**
     * @param  'core'|'feature'  $tier
     * @param  list<string>  $dependsOn  keys of the modules this one needs
     * @param  array<string, string>  $permissions  permission key => label translation key
     * @param  array<string, list<string>>  $roleGrants  role value => permission keys
     * @param  list<array<string, mixed>>  $nav
     * @param  class-string  $provider  the module's service provider
     * @param  array<string, SettingDefinition>  $settings  setting key => definition; each key starts with "{key}."
     * @param  ModuleSwitch|null  $switch
     */
    public function __construct(
        public string $key,
        public string $tier,
        public array $dependsOn,
        public array $permissions,
        public array $roleGrants,
        public array $nav,
        public string $provider,
        public array $settings = [],
        public ?array $switch = null,
    ) {}

    /** Whether a school switches this module on and off (school_modules); otherwise it is always on. */
    public function isSwitchable(): bool
    {
        return $this->switch !== null;
    }

    /**
     * @param  array<array-key, mixed>  $data  the array returned by a `module.php`
     */
    public static function fromArray(array $data): self
    {
        $key = $data['key'] ?? null;
        $tier = $data['tier'] ?? null;
        $provider = $data['provider'] ?? null;

        if (! is_string($key) || $key === '') {
            throw new InvalidArgumentException('Module manifest needs a non-empty string "key".');
        }

        if ($tier !== self::TIER_CORE && $tier !== self::TIER_FEATURE) {
            throw new InvalidArgumentException("Module [{$key}] tier must be 'core' or 'feature'.");
        }

        if (! is_string($provider) || ! class_exists($provider)) {
            throw new InvalidArgumentException("Module [{$key}] needs a \"provider\" class.");
        }

        $permissions = self::stringMap($data['permissions'] ?? [], $key, 'permissions');
        $switch = self::switchOf($data['switch'] ?? null, $key, $permissions);

        if ($switch !== null && $tier === self::TIER_CORE) {
            throw new InvalidArgumentException("Module [{$key}] is core, so always on: it cannot declare a switch.");
        }

        return new self(
            key: $key,
            tier: $tier,
            dependsOn: self::stringList($data['dependsOn'] ?? [], $key, 'dependsOn'),
            permissions: $permissions,
            roleGrants: self::roleGrants($data['roleGrants'] ?? [], $key),
            nav: self::navList($data['nav'] ?? [], $key),
            provider: $provider,
            settings: self::settingsOf($data['settings'] ?? [], $key, $permissions),
            switch: $switch,
        );
    }

    /**
     * @param  array<string, string>  $permissions  the module's own permissions (a setting's must be one, or a Platform one)
     * @return array<string, SettingDefinition>
     */
    private static function settingsOf(mixed $value, string $key, array $permissions): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException("Module [{$key}] settings must be a map of setting definitions.");
        }

        $settings = [];
        foreach ($value as $name => $data) {
            if (! is_string($name) || ! str_starts_with($name, $key.'.') || ! is_array($data)) {
                throw new InvalidArgumentException("Module [{$key}] settings must be keyed \"{$key}.<name>\" with a definition each.");
            }
            $definition = SettingDefinition::fromArray($name, $data);
            if ($definition->permission !== null && ! isset($permissions[$definition->permission]) && ! isset(PermissionRegistry::PLATFORM_PERMISSIONS[$definition->permission])) {
                throw new InvalidArgumentException("Module [{$key}] setting [{$name}] names [{$definition->permission}], neither its own permission nor a Platform one.");
            }
            $settings[$name] = $definition;
        }

        return $settings;
    }

    /**
     * @param  array<string, string>  $permissions  the module's own permissions (a setup permission must be one)
     * @return ModuleSwitch|null
     */
    private static function switchOf(mixed $value, string $key, array $permissions): ?array
    {
        if ($value === null) {
            return null;
        }

        if (! is_array($value)) {
            throw new InvalidArgumentException("Module [{$key}] switch must be null or a map.");
        }

        $optional = function (string $name) use ($value, $key): ?string {
            $item = $value[$name] ?? null;

            return $item === null || (is_string($item) && $item !== '') ? $item : throw new InvalidArgumentException("Module [{$key}] switch.{$name} must be a string.");
        };

        $setupPermission = $optional('setupPermission');
        if ($setupPermission !== null && ! array_key_exists($setupPermission, $permissions)) {
            throw new InvalidArgumentException("Module [{$key}] switch.setupPermission [{$setupPermission}] is not one of its permissions.");
        }

        $readiness = $optional('readiness');
        if ($readiness !== null && ! is_subclass_of($readiness, ModuleReadiness::class)) {
            throw new InvalidArgumentException("Module [{$key}] switch.readiness must be a ModuleReadiness class.");
        }

        return [
            'requires' => self::stringList($value['requires'] ?? [], $key, 'switch.requires'),
            'setupPermission' => $setupPermission,
            'readiness' => $readiness,
            'startRoute' => $optional('startRoute'),
        ];
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value, string $key, string $field): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException("Module [{$key}] {$field} must be a list of strings.");
        }

        $items = [];
        foreach ($value as $item) {
            if (! is_string($item)) {
                throw new InvalidArgumentException("Module [{$key}] {$field} must be a list of strings.");
            }
            $items[] = $item;
        }

        return $items;
    }

    /**
     * @return array<string, string>
     */
    private static function stringMap(mixed $value, string $key, string $field): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException("Module [{$key}] {$field} must be a map of strings.");
        }

        $items = [];
        foreach ($value as $name => $item) {
            if (! is_string($name) || ! is_string($item)) {
                throw new InvalidArgumentException("Module [{$key}] {$field} must be a map of strings.");
            }
            $items[$name] = $item;
        }

        return $items;
    }

    /**
     * @return array<string, list<string>>
     */
    private static function roleGrants(mixed $value, string $key): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException("Module [{$key}] roleGrants must be a map of lists.");
        }

        $grants = [];
        foreach ($value as $role => $permissions) {
            if (! is_string($role)) {
                throw new InvalidArgumentException("Module [{$key}] roleGrants must be keyed by role.");
            }
            $grants[$role] = self::stringList($permissions, $key, "roleGrants.{$role}");
        }

        return $grants;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function navList(mixed $value, string $key): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException("Module [{$key}] nav must be a list of entries.");
        }

        $entries = [];
        foreach ($value as $entry) {
            if (! is_array($entry)) {
                throw new InvalidArgumentException("Module [{$key}] nav must be a list of entries.");
            }
            $typed = [];
            foreach ($entry as $name => $item) {
                if (! is_string($name)) {
                    throw new InvalidArgumentException("Module [{$key}] nav entries must be keyed by string.");
                }
                $typed[$name] = $item;
            }
            $entries[] = $typed;
        }

        return $entries;
    }
}
