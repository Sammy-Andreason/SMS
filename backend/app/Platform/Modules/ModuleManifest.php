<?php

declare(strict_types=1);

namespace App\Platform\Modules;

use InvalidArgumentException;

/**
 * What a module declares about itself in its `module.php`.
 *
 * The platform never imports from `Modules\`: the provider is carried here as a
 * class-name string and only resolved by the container.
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
     */
    public function __construct(
        public string $key,
        public string $tier,
        public array $dependsOn,
        public array $permissions,
        public array $roleGrants,
        public array $nav,
        public string $provider,
    ) {}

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

        return new self(
            key: $key,
            tier: $tier,
            dependsOn: self::stringList($data['dependsOn'] ?? [], $key, 'dependsOn'),
            permissions: self::stringMap($data['permissions'] ?? [], $key, 'permissions'),
            roleGrants: self::roleGrants($data['roleGrants'] ?? [], $key),
            nav: self::navList($data['nav'] ?? [], $key),
            provider: $provider,
        );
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
