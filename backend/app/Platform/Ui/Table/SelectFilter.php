<?php

declare(strict_types=1);

namespace App\Platform\Ui\Table;

use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * A dropdown filter of a kit table. Only a value among its options is ever applied; anything else the client
 * sends (the value is URL state) is ignored.
 */
final readonly class SelectFilter
{
    /**
     * @param  Closure(): array<string, string>  $options  value => label translation key
     * @param  Closure(Builder<*>, string): mixed  $apply
     */
    private function __construct(
        public string $key,
        public string $labelKey,
        private Closure $options,
        private Closure $apply,
        public ?string $default = null,
    ) {}

    /**
     * @param  Closure(): array<string, string>  $options  value => label translation key
     * @param  Closure(Builder<*>, string): mixed  $apply  narrows the query to the chosen value
     */
    public static function make(string $key, string $labelKey, Closure $options, Closure $apply): self
    {
        return new self($key, $labelKey, $options, $apply);
    }

    /** A `status` filter on `archived_at`: active (null) or archived. */
    public static function archived(string $labelKey, string $activeKey, string $archivedKey): self
    {
        return self::make(
            'status',
            $labelKey,
            fn (): array => ['active' => $activeKey, 'archived' => $archivedKey],
            fn (Builder $query, string $value) => $value === 'active' ? $query->whereNull('archived_at') : $query->whereNotNull('archived_at'),
        );
    }

    /** The value applied when the URL names none for this filter (an explicit empty value still means all). */
    public function default(string $value): self
    {
        return new self($this->key, $this->labelKey, $this->options, $this->apply, $value);
    }

    /** @return array<string, string> value => label translation key */
    public function options(): array
    {
        return ($this->options)();
    }

    public function allows(mixed $value): bool
    {
        return is_string($value) && array_key_exists($value, $this->options());
    }

    /** @param  Builder<*>  $query */
    public function apply(Builder $query, string $value): void
    {
        ($this->apply)($query, $value);
    }
}
