<?php

declare(strict_types=1);

namespace App\Platform\Files;

use RuntimeException;

/**
 * An uploaded sheet the import cannot read (SheetFile, XlsxCells::scan()): not a workbook or CSV it can open, past a
 * limit, a formula saved with no result or a number cell's text too long (`$cell`, its reference). Each import says
 * it in its own words; none quotes a cell's value.
 */
final class SheetRefused extends RuntimeException
{
    public const string UNREADABLE = 'unreadable';

    public const string TOO_LARGE = 'too_large';

    public const string FORMULA_UNSAVED = 'formula_unsaved';

    public const string NUMBER_TOO_LONG = 'number_too_long';

    private function __construct(public readonly string $reason, public readonly ?string $cell = null)
    {
        parent::__construct("The sheet cannot be read: {$reason}.");
    }

    public static function unreadable(): self
    {
        return new self(self::UNREADABLE);
    }

    public static function tooLarge(): self
    {
        return new self(self::TOO_LARGE);
    }

    public static function formulaUnsaved(string $cell): self
    {
        return new self(self::FORMULA_UNSAVED, $cell);
    }

    public static function numberTooLong(string $cell): self
    {
        return new self(self::NUMBER_TOO_LONG, $cell);
    }

    /** The row of $cell (`E4` is 4), or 0 when the refusal is of the file as a whole. */
    public function row(): int
    {
        return $this->cell !== null && preg_match('/(\d+)$/', $this->cell, $m) === 1 ? (int) $m[1] : 0;
    }

    /** The column letter of $cell (`E4` is E), or '' when there is none. */
    public function column(): string
    {
        return $this->cell !== null && preg_match('/^([A-Z]+)/', $this->cell, $m) === 1 ? $m[1] : '';
    }
}
