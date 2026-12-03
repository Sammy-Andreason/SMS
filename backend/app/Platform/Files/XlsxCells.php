<?php

declare(strict_types=1);

namespace App\Platform\Files;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;

/**
 * How an uploaded sheet's cells are read as text, for every import (the student import, Task 16; the opening balances
 * import, C15; simplify C15 #1): trimmed text, a whole number without ".0", another number as PHP writes it, a
 * boolean as TRUE or FALSE, a date as Y-m-d; a date column's number cell as an Excel date serial; and a column's
 * letter, by which a header problem names a cell without quoting it. A formula cell is read as the result the
 * spreadsheet saved with it (phase C review I4: an amount typed as `=B2*3`); one saved with no result (or an error)
 * is read as its formula text, so the row is refused rather than read as blank.
 */
final class XlsxCells
{
    /** A cell as an import reads it. */
    public static function text(Cell $cell): string
    {
        $value = self::value($cell);

        return match (true) {
            is_string($value) => trim($value),
            is_int($value) => (string) $value,
            is_float($value) => is_finite($value) && floor($value) === $value ? sprintf('%.0f', $value) : (string) $value,
            is_bool($value) => $value ? 'TRUE' : 'FALSE',
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            default => '',
        };
    }

    /**
     * A date column's cell as text: a number cell is an Excel date serial (a date typed into a cell with no date
     * format: days since 30 December 1899, Excel's 1900 date system), as Y-m-d; any other cell as text() reads it, so
     * "2015" typed as text stays "2015" (and is refused).
     */
    public static function date(Cell $cell): string
    {
        $value = self::value($cell);

        if ((is_int($value) || is_float($value)) && $value >= 1 && $value < 2958466 && floor((float) $value) === (float) $value) {
            return (new DateTimeImmutable('1899-12-30', new DateTimeZone('UTC')))->modify('+'.(int) $value.' days')->format('Y-m-d');
        }

        return self::text($cell);
    }

    /** The cell's value; a formula cell's saved result, or its formula when it has none. */
    private static function value(Cell $cell): mixed
    {
        return $cell instanceof FormulaCell ? ($cell->getComputedValue() ?? $cell->getValue()) : $cell->getValue();
    }

    /** The spreadsheet's letter for a 0-based column index: 0 is A, 26 is AA. */
    public static function letter(int $index): string
    {
        $letter = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letter = chr(65 + ($n - 1) % 26).$letter;
        }

        return $letter;
    }
}
