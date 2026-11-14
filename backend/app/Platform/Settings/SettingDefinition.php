<?php

declare(strict_types=1);

namespace App\Platform\Settings;

use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\Validator;

/**
 * One registered setting: its key, type, default and validation rules, from a manifest's `settings` (or
 * PlatformSettings). A default is a plain value of the type, or a named computed default (computed()), which is
 * worked out from the school when read: manifests stay plain data, and every computation is named here.
 */
final readonly class SettingDefinition
{
    /** The first 20 characters of the school's name (the receipt's short name, D29). */
    public const string SCHOOL_NAME_SHORT = 'school.name_first_20';

    private const array COMPUTED = [self::SCHOOL_NAME_SHORT];

    /**
     * @param  list<string>  $rules  Laravel validation rules the value must also pass
     * @param  string|null  $permission  the permission SaveSetting requires of the request's access, if any
     */
    private function __construct(
        public string $key,
        public SettingType $type,
        private mixed $default,
        private ?string $computed,
        public array $rules,
        public ?string $permission,
    ) {}

    /**
     * A manifest default worked out from the school when read, by name.
     *
     * @return array{computed: string}
     */
    public static function computed(string $name): array
    {
        if (! in_array($name, self::COMPUTED, true)) {
            throw new InvalidSettingValue("No computed setting default is named [{$name}].");
        }

        return ['computed' => $name];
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

        $default = $data['default'];
        $computed = is_array($default) && array_keys($default) === ['computed'] && is_string($default['computed']) ? $default['computed'] : null;

        if ($computed !== null) {
            self::computed($computed);
            $default = null;
        }

        $definition = new self($key, $type, $default, $computed, $rules, $permission);

        if ($computed === null && ! $definition->accepts($default)) {
            throw InvalidSettingValue::in($key, 'has a default that is not a valid '.$type->value);
        }

        return $definition;
    }

    /** Whether $value is of the type and passes the rules. */
    public function accepts(mixed $value): bool
    {
        if (! $this->type->accepts($value)) {
            return false;
        }

        return $this->rules === [] || Validator::make(['value' => $value], ['value' => $this->rules])->passes();
    }

    /** The default in $school. */
    public function defaultFor(School $school): mixed
    {
        return match ($this->computed) {
            null => $this->default,
            self::SCHOOL_NAME_SHORT => mb_substr($school->name, 0, 20),
            default => throw new InvalidSettingValue("No computed setting default is named [{$this->computed}]."),
        };
    }
}
