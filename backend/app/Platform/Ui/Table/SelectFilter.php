<?php

declare(strict_types=1);

namespace App\Platform\Ui\Table;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * A dropdown filter of a kit table. Only a value among its options is ever applied; anything else the client
 * sends (the value is URL state) is ignored.
 */
final readonly class SelectFilter
{
    /**
     * The value of the "All" option of a filter that has a default: a value of its own, because Livewire drops an
     * empty value from the URL, and a reload would then fall back to the default. Reserved: no filter may use it.
     */
    public const string ALL = 'all';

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
        private bool $literal = false,
    ) {}

    /**
     * @param  Closure(): array<string, string>  $options  value => label translation key (never the value "all")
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

    /** The value applied when the URL names none for this filter; its "All" option is then the value ALL. */
    public function default(string $value): self
    {
        return new self($this->key, $this->labelKey, $this->options, $this->apply, $value, $this->literal);
    }

    /** The options' labels are text to show as it is (a class's name), not translation keys. */
    public function literalLabels(): self
    {
        return new self($this->key, $this->labelKey, $this->options, $this->apply, $this->default, true);
    }

    /** @return array<string, string> value => label (a translation key, or the text itself with literalLabels) */
    public function options(): array
    {
        $options = ($this->options)();

        if (array_key_exists(self::ALL, $options)) {
            throw new LogicException("Filter [{$this->key}] uses the reserved value [".self::ALL.'].');
        }

        return $options;
    }

    /** @return array<string, string> value => the label to show (escaped by the view) */
    public function labels(): array
    {
        return $this->literal ? $this->options() : array_map(fn (string $key): string => (string) __($key), $this->options());
    }

    /** The value of this filter's "All" option. */
    public function allValue(): string
    {
        return $this->default === null ? '' : self::ALL;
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
