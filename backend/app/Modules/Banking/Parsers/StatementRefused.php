<?php

declare(strict_types=1);

namespace App\Modules\Banking\Parsers;

use RuntimeException;

/**
 * A statement file the parser cannot read, in words: the row of the file it stopped at (0 for the file as a whole) and
 * why, as a translation key and its placeholders. It never quotes a cell's content beyond its row and column.
 */
final class StatementRefused extends RuntimeException
{
    /**
     * @param  array<string, string>  $replace
     */
    public function __construct(public readonly int $row, public readonly string $reasonKey, public readonly array $replace = [])
    {
        parent::__construct($reasonKey);
    }

    /** Why, in words. */
    public function reason(): string
    {
        return (string) __($this->reasonKey, $this->replace);
    }

    /** Why, with the row when there is one: "Row 12: ...". */
    public function message(): string
    {
        return $this->row === 0 ? $this->reason() : (string) __('banking.statement.row', ['row' => (string) $this->row, 'reason' => $this->reason()]);
    }
}
