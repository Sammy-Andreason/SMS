<?php

declare(strict_types=1);

namespace App\Platform\Ui\Table;

use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One column of a kit table (WithDataTable). The key is a column of the table's query: it is what search and
 * sorting use, so only declared keys ever reach SQL. A sortable column must be NOT NULL (cursor paging compares
 * the sort value; a NULL never compares).
 */
final class Column
{
    private bool $sortable = false;

    private bool $searchable = false;

    private ?Closure $format = null;

    private ?Closure $badge = null;

    private ?Closure $link = null;

    private function __construct(public readonly string $key, public readonly string $labelKey) {}

    /** @param  string  $labelKey  translation key of the header */
    public static function make(string $key, string $labelKey): self
    {
        return new self($key, $labelKey);
    }

    /** The `archived_at` column as a pill: $activeKey (good) while it is null, else $archivedKey (mute). */
    public static function archivedStatus(string $labelKey, string $activeKey, string $archivedKey): self
    {
        return self::make('archived_at', $labelKey)
            ->format(fn (Model $row): string => __($row->getAttribute('archived_at') === null ? $activeKey : $archivedKey))
            ->badge(fn (Model $row): string => $row->getAttribute('archived_at') === null ? 'good' : 'mute');
    }

    public function sortable(): self
    {
        $this->sortable = true;

        return $this;
    }

    /** Searched with a case-insensitive substring match (ilike). */
    public function searchable(): self
    {
        $this->searchable = true;

        return $this;
    }

    /**
     * The cell text (escaped when shown): a closure taking the table's own model, e.g. fn (Student $row): string.
     * (Typed by the screen, so it is checked when called rather than declared here as Closure(Model).)
     */
    public function format(Closure $format): self
    {
        $this->format = $format;

        return $this;
    }

    /** Shows the cell as a pill: a closure taking the row and returning good, warn, bad, info or mute. */
    public function badge(Closure $tone): self
    {
        $this->badge = $tone;

        return $this;
    }

    /**
     * Shows the cell as a link: a closure taking the row and returning its URL, or null for plain text (e.g. when
     * the user may not open the row's form).
     */
    public function link(Closure $url): self
    {
        $this->link = $url;

        return $this;
    }

    /** The cell's link for the row, or null. */
    public function url(Model $row): ?string
    {
        if ($this->link === null) {
            return null;
        }

        $url = ($this->link)($row);

        return is_string($url) && $url !== '' ? $url : null;
    }

    public function isSortable(): bool
    {
        return $this->sortable;
    }

    public function isSearchable(): bool
    {
        return $this->searchable;
    }

    public function text(Model $row): string
    {
        if ($this->format !== null) {
            $text = ($this->format)($row);

            return is_string($text) ? $text : throw new LogicException("Column [{$this->key}] format() must return a string.");
        }

        $value = $row->getAttribute($this->key);

        return match (true) {
            $value instanceof BackedEnum => (string) $value->value,
            is_scalar($value) || $value instanceof \Stringable => (string) $value,
            default => '',
        };
    }

    /** The pill tone for the row, or null when the column is not a badge (or the tone is unknown). */
    public function tone(Model $row): ?string
    {
        if ($this->badge === null) {
            return null;
        }

        $tone = ($this->badge)($row);

        return in_array($tone, ['good', 'warn', 'bad', 'info', 'mute'], true) ? $tone : 'mute';
    }
}
