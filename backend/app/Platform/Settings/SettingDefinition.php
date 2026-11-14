<?php

declare(strict_types=1);

namespace App\Platform\Settings;

use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\Validator;

/**
 * One registered setting: its key, type, default, validation rules and the permission that may change it, from a
 * manifest's `settings` (fromArray) or PlatformSettings (make). The default is a plain value of the type, or a
 * ComputedDefault worked out from the school when read.
 */
final readonly class SettingDefinition
{
    /**
     * @param  list<string>  $rules  Laravel validation rules a saved value must also pass
     * @param  string|null  $permission  the permission SaveSetting requires of the request's access, if any
     */
    private function __construct(
        public string $key,
        public SettingType $type,
        private mixed $default,
        public array $rules,
        public ?string $permission,
    ) {}

    /**
     * @param  list<string>  $rules
     */
    public static function make(string $key, SettingType $type, mixed $default, array $rules = [], ?string $permission = null): self
    {
        $definition = new self($key, $type, $default, $rules, $permission);

        if (! $default instanceof ComputedDefault && ! $definition->accepts($default)) {
            throw InvalidSettingValue::in($key, 'has a default that is not a valid '.$type->value);
        }

        return $definition;
    }

    /**
     * @param  array<array-key, mixed>  $data  a manifest entry: type, default, optional rules and permission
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
        if ($permission !== null && (! is_string($permission) || $permission === '')) {
            throw InvalidSettingValue::in($key, 'permission must be a permission key');
        }

        return self::make($key, $type, $data['default'], $rules, $permission);
    }

    /** Whether $value is of the type and passes the rules. */
    public function accepts(mixed $value): bool
    {
        return $this->type->accepts($value)
            && ($this->rules === [] || Validator::make(['value' => $value], ['value' => $this->rules])->passes());
    }

    public function defaultFor(School $school): mixed
    {
        return $this->default instanceof ComputedDefault ? $this->default->valueFor($school) : $this->default;
    }
}
