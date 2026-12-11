<?php

declare(strict_types=1);

namespace App\Platform\Ui\Table;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One column of a kit table (WithDataTable). The key is a column of the table's query: it is what search and
 * sorting use, so only declared keys ever reach SQL. A sortable column must be NOT NULL (cursor paging compares
 * the sort value; a NULL never compares). A column may instead sort on another table's value (JoinedSort), and be
 * searched on further columns of its own table (a name shown from two).
 */
final class Column
{
    /** How the kit shows a date: 1 Mar 2026. */
    public const string DATE_FORMAT = 'j M Y';

    private bool $sortable = false;

    private bool $searchable = false;

    /** @var list<string> the own-table columns searched, when searchable */
    private array $searchKeys = [];

    private ?JoinedSort $joinedSort = null;

    private ?Closure $format = null;

    private ?Closure $badge = null;

    private ?Closure $link = null;

    private bool $keepsLines = false;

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

    /** A date column of the row (a date cast; a calendar date, not a moment), shown the kit's one way; blank if null. */
    public static function date(string $key, string $labelKey): self
    {
        return self::make($key, $labelKey)->format(function (Model $row) use ($key): string {
            $value = $row->getAttribute($key);

            return $value instanceof DateTimeInterface ? $value->format(self::DATE_FORMAT) : '';
        });
    }

    /** The cell keeps the text's line breaks (a message of several paragraphs). */
    public function keepLines(): self
    {
        $this->keepsLines = true;

        return $this;
    }

    public function keepsLines(): bool
    {
        return $this->keepsLines;
    }

    /** Sortable on its key, or on another table's value ($by; the key is then only the column's name in the URL). */
    public function sortable(?JoinedSort $by = null): self
    {
        $this->sortable = true;
        $this->joinedSort = $by;

        return $this;
    }

    /** Searched with a case-insensitive substring match (ilike) on its key, and on $also (columns of its own table). */
    public function searchable(string ...$also): self
    {
        $this->searchable = true;
        // array_values: named arguments would give the variadic string keys.
        $this->searchKeys = array_values([$this->key, ...$also]);

        return $this;
    }

    /** @return list<string> */
    public function searchKeys(): array
    {
        return $this->searchKeys;
    }

    public function joinedSort(): ?JoinedSort
    {
        return $this->joinedSort;
    }

    /** The cell text (escaped when shown): fn (Student $row): string, typed by the screen. */
    public function format(Closure $format): self
    {
        $this->format = $format;

        return $this;
    }

    /** Shows the cell as a pill: fn (row) returning good, warn, bad, info or mute (null: no pill, plain text). */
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

    /** The pill tone for the row: null when the column is not a badge or the row has none; mute for an unknown tone. */
    public function tone(Model $row): ?string
    {
        if ($this->badge === null) {
            return null;
        }

        $tone = ($this->badge)($row);

        if ($tone === null) {
            return null;
        }

        return in_array($tone, ['good', 'warn', 'bad', 'info', 'mute'], true) ? $tone : 'mute';
    }
}
