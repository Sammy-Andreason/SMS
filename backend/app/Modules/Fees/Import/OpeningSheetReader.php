<?php

declare(strict_types=1);

namespace App\Modules\Fees\Import;

use App\Platform\Files\SheetFile;
use App\Platform\Files\SheetRefused;
use App\Platform\Files\XlsxBytes;
use App\Platform\Files\XlsxCells;
use OpenSpout\Common\Entity\Row;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reads the first sheet of an uploaded opening balances .xlsx (C15), as the student import reads its own (Task 16):
 * the first row not blank is the header, each cell matched to a column ignoring case and whitespace; each later row
 * not wholly blank becomes its sheet row number and its cells as text, by column (a number cell its digits, an Excel
 * date `Y-m-d`, text trimmed). A problem with the file itself (not a workbook, no rows, a column missing, unknown or
 * repeated, too many rows) is a message for the header row; none quotes a cell. The template is the header alone.
 */
final class OpeningSheetReader
{
    /** The sheet's columns, in the template's order. */
    public const array COLUMNS = ['admission_no', 'owed_amount', 'original_due_on', 'credit_amount', 'deposit', 'not_billed'];

    /**
     * The columns the header must have (not_billed may be left out: then no one is marked; deposit too, pilot plan
     * B2.3: a sheet made from the template before it had the column still reads).
     */
    public const array REQUIRED = ['admission_no', 'owed_amount', 'original_due_on', 'credit_amount'];

    /** The column that holds a date. */
    public const string DATE_COLUMN = 'original_due_on';

    /**
     * The most data rows one file may hold: the commit records every row in one transaction (a journal each) within
     * its job's timeout, as the student import's limit (a larger school uploads one file per class or two).
     */
    public const int MAX_ROWS = 300;

    public const string FILENAME = 'opening-balances-template.xlsx';

    /**
     * @return array{errors: list<string>, rows: list<array{row: int, fields: array<string, string>}>}
     */
    public function read(string $path): array
    {
        // The first sheet (SheetFile): a formula saved with no result refused by its cell, anything else unreadable.
        try {
            $sheet = SheetFile::open($path, xlsx: true);
        } catch (SheetRefused $refused) {
            return ['errors' => [self::refused($refused)], 'rows' => []];
        }

        try {
            return self::sheet($sheet->rows());
        } catch (SheetRefused $refused) {
            return ['errors' => [self::refused($refused)], 'rows' => []];
        } finally {
            $sheet->close();
        }
    }

    /** SheetFile's refusal in this import's words. */
    private static function refused(SheetRefused $refused): string
    {
        return match ($refused->reason) {
            SheetRefused::FORMULA_UNSAVED => (string) __('fees.opening.import.error.formula_unsaved', ['cell' => (string) $refused->cell]),
            SheetRefused::NUMBER_TOO_LONG => (string) __('fees.opening.import.error.number_too_long', ['cell' => (string) $refused->cell]),
            SheetRefused::TOO_LARGE => (string) __('fees.opening.import.error.too_large'),
            default => (string) __('fees.opening.import.error.unreadable'),
        };
    }

    /** The template: the header row alone. */
    public static function template(): StreamedResponse
    {
        return XlsxBytes::template(self::FILENAME, self::COLUMNS);
    }

    /**
     * @param  iterable<int, Row>  $sheetRows
     * @return array{errors: list<string>, rows: list<array{row: int, fields: array<string, string>}>}
     */
    private static function sheet(iterable $sheetRows): array
    {
        $columns = null;
        $rows = [];
        foreach ($sheetRows as $number => $row) {
            $cells = array_map(XlsxCells::text(...), $row->cells);
            if ($columns === null) {
                if (implode('', $cells) !== '') {
                    [$columns, $errors] = self::header($cells);
                    if ($errors !== []) {
                        return ['errors' => $errors, 'rows' => []];
                    }
                }

                continue;
            }

            $fields = [];
            foreach ($columns as $index => $column) {
                $cell = $row->cells[$index] ?? null;
                $fields[$column] = $cell !== null && $column === self::DATE_COLUMN ? XlsxCells::date($cell) : ($cells[$index] ?? '');
            }
            if (implode('', $fields) === '') {
                continue;
            }
            if (count($rows) === self::MAX_ROWS) {
                return ['errors' => [(string) __('fees.opening.import.error.too_many_rows', ['max' => self::MAX_ROWS])], 'rows' => []];
            }
            $rows[] = ['row' => $number, 'fields' => $fields + array_fill_keys(self::COLUMNS, '')];
        }

        return $rows === [] ? ['errors' => [(string) __('fees.opening.import.error.empty')], 'rows' => []] : ['errors' => [], 'rows' => $rows];
    }

    /**
     * Each header cell's column (cell index => column), or the header's problems: a required column missing, an
     * unknown column (named by its letter, never its text) or one repeated.
     *
     * @param  array<int, string>  $cells
     * @return array{array<int, string>, list<string>}
     */
    private static function header(array $cells): array
    {
        $columns = [];
        $errors = [];
        foreach ($cells as $index => $cell) {
            $column = mb_strtolower((string) preg_replace('/\s+/u', '_', $cell));
            if ($column === '') {
                continue;
            }
            if (! in_array($column, self::COLUMNS, true)) {
                $errors[] = (string) __('fees.opening.import.error.unknown_column', ['column' => XlsxCells::letter($index)]);
            } elseif (in_array($column, $columns, true)) {
                $errors[] = (string) __('fees.opening.import.error.duplicate_column', ['column' => $column]);
            } else {
                $columns[$index] = $column;
            }
        }
        $missing = [];
        foreach (self::REQUIRED as $required) {
            if (! in_array($required, $columns, true)) {
                $missing[] = (string) __('fees.opening.import.error.missing_column', ['column' => $required]);
            }
        }

        return [$columns, [...$missing, ...$errors]];
    }
}
