<?php

declare(strict_types=1);

namespace App\Platform\Modules;

use App\Platform\Settings\Contracts\ModuleReadiness;
use InvalidArgumentException;

/**
 * A switchable module's `switch` (ruling R2, see SwitchModule): the modules it `requires` on before it may be
 * switched on, its own `setupPermission` that may switch it on the first time, a `readiness` check, and the
 * `startRoute` that switches it on (the one route of the module without `module:`).
 */
final readonly class ModuleSwitch
{
    /**
     * @param  list<string>  $requires
     * @param  class-string<ModuleReadiness>|null  $readiness
     */
    public function __construct(
        public array $requires = [],
        public ?string $setupPermission = null,
        public ?string $readiness = null,
        public ?string $startRoute = null,
    ) {}

    /**
     * @param  array<array-key, mixed>  $value  a manifest's `switch`
     * @param  array<string, string>  $permissions  the module's own permissions (a setup permission must be one)
     */
    public static function fromArray(array $value, string $module, array $permissions): self
    {
        $optional = function (string $name) use ($value, $module): ?string {
            $item = $value[$name] ?? null;

            return $item === null || (is_string($item) && $item !== '') ? $item : throw new InvalidArgumentException("Module [{$module}] switch.{$name} must be a string.");
        };

        $setupPermission = $optional('setupPermission');
        if ($setupPermission !== null && ! array_key_exists($setupPermission, $permissions)) {
            throw new InvalidArgumentException("Module [{$module}] switch.setupPermission [{$setupPermission}] is not one of its permissions.");
        }

        $readiness = $optional('readiness');
        if ($readiness !== null && ! is_subclass_of($readiness, ModuleReadiness::class)) {
            throw new InvalidArgumentException("Module [{$module}] switch.readiness must be a ModuleReadiness class.");
        }

        $requires = $value['requires'] ?? [];
        if (! is_array($requires) || ! array_is_list($requires)) {
            throw new InvalidArgumentException("Module [{$module}] switch.requires must be a list of strings.");
        }
        $keys = [];
        foreach ($requires as $required) {
            $keys[] = is_string($required) ? $required : throw new InvalidArgumentException("Module [{$module}] switch.requires must be a list of strings.");
        }

        return new self($keys, $setupPermission, $readiness, $optional('startRoute'));
    }
}
