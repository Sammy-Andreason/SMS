<?php

declare(strict_types=1);

namespace App\Platform\Files;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\ErrorCell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use ZipArchive;

/**
 * How an uploaded sheet's cells are read as text, for every import (the student import, Task 16; the opening balances
 * import, C15; simplify C15 #1): trimmed text, a whole number without ".0", another number as PHP writes it, a
 * boolean as TRUE or FALSE, a date as Y-m-d; a date column's number cell as an Excel date serial; and a column's
 * letter, by which a header problem names a cell without quoting it. A formula cell is read as the result the
 * spreadsheet saved with it (phase C review I4: an amount typed as `=B2*3`); one saved with no result (or an error)
 * is read as its formula text, so the row is refused rather than read as blank; a numeric formula saved with no result
 * reads as 0 in openspout, which only formulas() can tell from the sheet's XML.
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

    /**
     * Whether $cell is a formula saved with no result (or an error): text() then reads its formula, which an import
     * that must not take a formula as data (a bank statement, F2) refuses instead.
     */
    public static function unsaved(Cell $cell): bool
    {
        return ($cell instanceof FormulaCell && $cell->getComputedValue() === null) || $cell instanceof ErrorCell;
    }

    /** The largest sheet XML formulas() reads, uncompressed. */
    public const int MAX_SHEET_BYTES = 64 * 1024 * 1024;

    /**
     * What the workbook at $path holds in formulas, read from its sheets' XML, as openspout cannot tell: whether any
     * sheet has a formula at all (`formulas`), and the first cell, by its reference (`E4`), whose formula was saved with
     * no result (`unsaved`: an `<f>` and no `<v>`; openspout reads that as 0). openspout also reads a text cell that
     * begins with `=` as a formula with no result; in a workbook with no formula at all, every such cell is text. A
     * file that is not a workbook has neither; a sheet larger than MAX_SHEET_BYTES counts as `unsaved` `A1` (refused).
     *
     * @return array{formulas: bool, unsaved: string|null}
     */
    public static function formulas(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return ['formulas' => false, 'unsaved' => null];
        }

        try {
            $formulas = false;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false || preg_match('#^xl/worksheets/[^/]+\.xml$#', $stat['name']) !== 1) {
                    continue;
                }
                if ($stat['size'] > self::MAX_SHEET_BYTES) {
                    return ['formulas' => true, 'unsaved' => 'A1'];
                }
                $xml = (string) $zip->getFromIndex($i);
                // Each cell with content: <c r="E4" ...>...</c>, plain or with a namespace prefix.
                preg_match_all('#<(?:\w+:)?c\b((?:[^>/]|/(?!>))*)>(.*?)</(?:\w+:)?c>#s', $xml, $cells, PREG_SET_ORDER);
                foreach ($cells as $cell) {
                    if (preg_match('#<(?:\w+:)?f[\s/>]#', $cell[2]) !== 1) {
                        continue;
                    }
                    $formulas = true;
                    if (preg_match('#<(?:\w+:)?v[\s/>]#', $cell[2]) !== 1) {
                        return ['formulas' => true, 'unsaved' => preg_match('#\br="([A-Z]+\d+)"#', $cell[1], $ref) === 1 ? $ref[1] : 'A1'];
                    }
                }
            }

            return ['formulas' => $formulas, 'unsaved' => null];
        } finally {
            $zip->close();
        }
    }

    /** Whether $cell holds a date the spreadsheet itself typed as a date (not text that reads like one). */
    public static function isDate(Cell $cell): bool
    {
        return self::value($cell) instanceof DateTimeInterface;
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
