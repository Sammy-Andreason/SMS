<?php

declare(strict_types=1);

namespace App\Modules\People\Import;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;

/**
 * Reads the first sheet of an uploaded .xlsx into the import's rows (Task 16). The first row is the header: each
 * cell is matched to a template column ignoring case and whitespace ("First Name" is first_name). Each later row
 * that is not wholly blank becomes its sheet row number and its cells as text, by column: a number cell is its
 * digits ("17123456", not "17123456.0"), an Excel date is `Y-m-d`, text is trimmed. Problems with the file itself
 * (not a workbook, no header, a column missing or unknown, too many rows) are messages for the header row; they
 * never quote a cell's value.
 */
final class StudentSheetReader
{
    /** The columns that hold a date. */
    public const array DATE_COLUMNS = ['date_of_birth', 'application_date'];

    /**
     * The most data rows one file may hold. The commit saves every row in one transaction, and its time per row
     * still grows with the transaction (measured 2026-11-15 on a busy laptop, with the rows' Actions flat: 300 rows
     * 4.6 to 12 s, 1000 rows 14 to 56 s), so a file is kept well within CommitStudentImport's timeout. A larger
     * school uploads one file per class or two.
     */
    public const int MAX_ROWS = 300;

    /**
     * @return array{errors: list<string>, rows: list<array{row: int, fields: array<string, string>}>}
     */
    public function read(string $path): array
    {
        try {
            return ['errors' => [], 'rows' => $this->rows($path)];
        } catch (UnreadableSheet $e) {
            return ['errors' => $e->messages, 'rows' => []];
        }
    }

    /**
     * @return list<array{row: int, fields: array<string, string>}>
     */
    private function rows(string $path): array
    {
        // Empty rows are kept so the iterator's key is the sheet's own row number (the one Excel shows).
        $reader = new Reader(new Options(SHOULD_PRESERVE_EMPTY_ROWS: true));

        try {
            $reader->open($path);

            foreach ($reader->getSheetIterator() as $sheet) {
                return $this->readSheet($sheet->getRowIterator());
            }
        } catch (UnreadableSheet $e) {
            throw $e;
        } catch (Throwable) {
            // openspout throws for anything it cannot open or parse (not a zip, no sheet, bad XML).
            throw UnreadableSheet::unreadable();
        } finally {
            $reader->close();
        }

        throw UnreadableSheet::unreadable();
    }

    /**
     * @param  iterable<int, Row>  $sheetRows
     * @return list<array{row: int, fields: array<string, string>}>
     */
    private function readSheet(iterable $sheetRows): array
    {
        $columns = null;
        $dates = [];
        $rows = [];

        foreach ($sheetRows as $number => $row) {
            $cells = array_map(self::text(...), $row->cells);

            if ($columns === null) {
                if (implode('', $cells) !== '') {
                    [$columns, $dates] = self::header($cells);
                }

                continue;
            }

            $fields = [];
            foreach ($columns as $index => $column) {
                $cell = $row->cells[$index] ?? null;
                $fields[$column] = $cell !== null && isset($dates[$index]) ? self::date($cell) : ($cells[$index] ?? '');
            }

            if (implode('', $fields) === '') {
                continue;
            }

            if (count($rows) === self::MAX_ROWS) {
                throw new UnreadableSheet([(string) __('people.import.error.too_many_rows', ['max' => self::MAX_ROWS])]);
            }

            $rows[] = ['row' => $number, 'fields' => $fields];
        }

        if ($rows === []) {
            throw new UnreadableSheet([(string) __('people.import.error.empty')]);
        }

        return $rows;
    }

    /**
     * The template column of each header cell (cell index => column), and the indexes of the date columns. A
     * header with a required column missing, an unknown or a repeated column is refused (UnreadableSheet).
     *
     * @param  array<int, string>  $cells
     * @return array{array<int, string>, array<int, true>}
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

            if (! in_array($column, ImportTemplate::columns(), true)) {
                // Named by its letter, never its text: a file with no header row has a student's CID here.
                $errors[] = (string) __('people.import.error.unknown_column', ['column' => self::letter($index)]);
            } elseif (in_array($column, $columns, true)) {
                $errors[] = (string) __('people.import.error.duplicate_column', ['column' => $column]);
            } else {
                $columns[$index] = $column;
            }
        }

        $missing = [];
        foreach (ImportTemplate::REQUIRED as $required) {
            if (! in_array($required, $columns, true)) {
                $missing[] = (string) __('people.import.error.missing_column', ['column' => $required]);
            }
        }

        if ($missing !== [] || $errors !== []) {
            throw new UnreadableSheet([...$missing, ...$errors]);
        }

        $dates = [];
        foreach ($columns as $index => $column) {
            if (in_array($column, self::DATE_COLUMNS, true)) {
                $dates[$index] = true;
            }
        }

        return [$columns, $dates];
    }

    /** The spreadsheet's letter for a 0-based column index: 0 is A, 26 is AA. */
    private static function letter(int $index): string
    {
        $letter = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letter = chr(65 + ($n - 1) % 26).$letter;
        }

        return $letter;
    }

    /**
     * A date column's cell as text: a number cell is an Excel date serial (a date typed into a cell with no date
     * format: days since 30 December 1899, Excel's 1900 date system), as Y-m-d; any other cell as text() reads it,
     * so "2015" typed as text stays "2015" (and is refused).
     */
    private static function date(Cell $cell): string
    {
        $value = $cell->getValue();

        if ((is_int($value) || is_float($value)) && $value >= 1 && $value < 2958466 && floor((float) $value) === (float) $value) {
            return (new DateTimeImmutable('1899-12-30', new DateTimeZone('UTC')))->modify('+'.(int) $value.' days')->format('Y-m-d');
        }

        return self::text($cell);
    }

    /** A cell as the import reads it: trimmed text, a whole number without ".0", a date as Y-m-d. */
    private static function text(Cell $cell): string
    {
        $value = $cell->getValue();

        return match (true) {
            is_string($value) => trim($value),
            is_int($value) => (string) $value,
            is_float($value) => is_finite($value) && floor($value) === $value ? sprintf('%.0f', $value) : (string) $value,
            is_bool($value) => $value ? 'TRUE' : 'FALSE',
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            default => '',
        };
    }
}
