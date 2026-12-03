<?php

declare(strict_types=1);

namespace App\Platform\Settings;

use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\Validator;

/**
 * One registered setting: its key, type, default, validation rules and the permission that may change it, from a
 * manifest's `settings` (fromArray) or PlatformSettings (make). The default is a plain value of the type, or a
 * ComputedDefault worked out from the school when read.
 *
 * A `nullable` setting may also be null, "not set yet" (the ledger's switch-over date until Books setup): its default
 * may be null, a save may clear it, and Settings' `...OrNull` readers read it. Only a nullable setting accepts null,
 * and the plain readers never return one, so a money limit is never silently absent.
 *
 * A `writeOnce` setting, once it holds a value, keeps it: SaveSetting refuses any other value, null included (the
 * switch-over date, which the books are dated from). Only SaveSetting::clearForReset(), a platform owner's reset, takes it
 * back to its default.
 *
 * A setting's permission may be a list: holding any one of them saves it (permits()).
 */
final readonly class SettingDefinition
{
    /**
     * @param  list<string>  $rules  Laravel validation rules a saved value must also pass
     * @param  list<string>  $permissions  the permissions SaveSetting requires one of on the request's access; none: no check
     */
    private function __construct(
        public string $key,
        public SettingType $type,
        private mixed $default,
        public array $rules,
        public array $permissions,
        public bool $nullable,
        public bool $writeOnce,
    ) {}

    /**
     * $permission is one permission, or a list of which any one will do (C13 carry 5: the reminder schedule is
     * fees.reminder.manage's and settings.money.manage's, design 6.1); null or an empty list for none.
     *
     * @param  list<string>  $rules
     * @param  string|list<string>|null  $permission
     */
    public static function make(string $key, SettingType $type, mixed $default, array $rules = [], string|array|null $permission = null, bool $nullable = false, bool $writeOnce = false): self
    {
        $definition = new self($key, $type, $default, $rules, $permission === null ? [] : (array) $permission, $nullable, $writeOnce);

        // Only the type here: manifests are read while the providers register, before the validator exists, so the
        // default meets its rules in checkDefault() (SettingDefinitions, when the settings are first read).
        if (! $default instanceof ComputedDefault && ! $definition->acceptsType($default)) {
            throw InvalidSettingValue::in($key, 'has a default that is not a valid '.$type->value);
        }

        return $definition;
    }

    /** Refuses a plain default that fails the setting's own rules (a computed default is worked out per school). */
    public function checkDefault(): void
    {
        if (! $this->default instanceof ComputedDefault && ! $this->accepts($this->default)) {
            throw InvalidSettingValue::in($this->key, 'has a default that does not pass its rules');
        }
    }

    /**
     * @param  array<array-key, mixed>  $data  a manifest entry: type, default, optional rules, permission, nullable and writeOnce
     */
    public static function fromArray(string $key, array $data): self
    {
        $type = is_string($data['type'] ?? null) ? SettingType::tryFrom($data['type']) : null;
        if ($type === null) {
            throw InvalidSettingValue::in($key, 'needs a type of '.implode(', ', array_column(SettingType::cases(), 'value')));
        }

        if (! array_key_exists('default', $data)) {
            throw InvalidSettingValue::in($key, 'needs a default');
        }

        $given = $data['rules'] ?? [];
        if (! is_array($given) || ! array_is_list($given)) {
            throw InvalidSettingValue::in($key, 'rules must be a list of strings');
        }
        $rules = [];
        foreach ($given as $rule) {
            $rules[] = is_string($rule) ? $rule : throw InvalidSettingValue::in($key, 'rules must be a list of strings');
        }

        $permission = $data['permission'] ?? null;
        $permissions = is_array($permission) && array_is_list($permission) ? $permission : [$permission];
        if ($permission !== null && ($permissions === [] || ! array_all($permissions, fn (mixed $one): bool => is_string($one) && $one !== ''))) {
            throw InvalidSettingValue::in($key, 'permission must be a permission key, or a list of them');
        }
        /** @var list<string> $permissions */
        $nullable = $data['nullable'] ?? false;
        if (! is_bool($nullable)) {
            throw InvalidSettingValue::in($key, 'nullable must be true or false');
        }

        $writeOnce = $data['writeOnce'] ?? false;
        if (! is_bool($writeOnce)) {
            throw InvalidSettingValue::in($key, 'writeOnce must be true or false');
        }

        return self::make($key, $type, $data['default'], $rules, $permission === null ? null : $permissions, $nullable, $writeOnce);
    }

    /** Whether whoever $holds says holds a permission may save this: one of its permissions, or none is asked. */
    public function permits(callable $holds): bool
    {
        return $this->permissions === [] || array_any($this->permissions, fn (string $permission): bool => $holds($permission) === true);
    }

    /** Whether $value is of the type and passes the rules, or is null for a nullable setting (the rules are for values). */
    public function accepts(mixed $value): bool
    {
        return $this->acceptsType($value)
            && ($value === null || $this->rules === [] || Validator::make(['value' => $value], ['value' => $this->rules])->passes());
    }

    /** Whether $value is of the type, or null for a nullable setting; the rules aside. */
    private function acceptsType(mixed $value): bool
    {
        return $value === null ? $this->nullable : $this->type->accepts($value);
    }

    public function defaultFor(School $school): mixed
    {
        return $this->default instanceof ComputedDefault ? $this->default->valueFor($school) : $this->default;
    }
}
