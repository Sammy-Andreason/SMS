<?php

declare(strict_types=1);

namespace App\Modules\Banking\Parsers;

use App\Platform\Http\FieldError;

/**
 * The column map of the generic statement reader (MappedParser, D44), as a bank account's `parser_options` hold it,
 * checked. Keys:
 *  - `header_row` (1 to 50): the row of the file holding the column names; the lines follow it;
 *  - `date`, `description` (required), `reference`, `balance` (optional): each a column name as the header row writes
 *    it (matched ignoring case and repeated spaces);
 *  - either `money_in` and `money_out` (two columns, each unsigned) or `amount` (one signed column: below nothing is
 *    money out), never both kinds;
 *  - `date_format`: one of DATE_FORMATS, how the bank writes a date as text (a cell the spreadsheet typed as a date
 *    needs none); nothing else is guessed;
 *  - `opening`, `closing` (both or neither): `{row, col}`, the cell holding the balance (`col` a column letter, as
 *    the cell sits outside the header's columns, above or below the lines); with neither, the import asks for both;
 *  - `cr_dr` (yes or no, default no): amounts and balances may end in "Cr" or "Dr" (Cr money in or in credit, Dr money
 *    out or overdrawn);
 *  - `delimiter` (`,` by default, or `;` or a tab, `\t`): what separates a CSV file's cells.
 * Refused field by field (`<key>|banking.format.*`) as SaveStatementFormat shows them on the format screen.
 */
final readonly class MappedFormat
{
    /** The date formats a bank's text dates may be read with (PHP's letters; the screen shows each as an example). */
    public const array DATE_FORMATS = ['d/m/Y', 'd-m-Y', 'd.m.Y', 'd/m/y', 'd-m-y', 'Y-m-d', 'Y/m/d', 'm/d/Y', 'd M Y', 'd-M-Y', 'd-M-y', 'j/n/Y', 'j M Y'];

    public const array DELIMITERS = [',', ';', "\t"];

    /** The column keys, in the order the format screen shows them. */
    public const array COLUMNS = ['date', 'description', 'reference', 'money_in', 'money_out', 'amount', 'balance'];

    public const int MAX_HEADER_ROW = 50;

    public const int MAX_NAME = 100;

    /** The highest row a balance cell may sit on. */
    public const int MAX_CELL_ROW = 20_000;

    /**
     * @param  array<string, string>  $columns  key => column name, the ones the format maps
     * @param  array{row: int, col: string}|null  $opening
     * @param  array{row: int, col: string}|null  $closing
     */
    private function __construct(
        public int $headerRow,
        public array $columns,
        public string $dateFormat,
        public ?array $opening,
        public ?array $closing,
        public bool $crDr,
        public string $delimiter,
    ) {}

    /**
     * @param  array<array-key, mixed>  $options
     */
    public static function from(array $options): self
    {
        $headerRow = $options['header_row'] ?? null;
        if (is_string($headerRow) && preg_match('/^\d{1,3}$/D', trim($headerRow)) === 1) {
            $headerRow = (int) trim($headerRow);
        }
        if (! is_int($headerRow) || $headerRow < 1 || $headerRow > self::MAX_HEADER_ROW) {
            throw new FieldError('header_row', 'banking.format.header_row_invalid', ['max' => (string) self::MAX_HEADER_ROW]);
        }

        $columns = [];
        foreach (self::COLUMNS as $key) {
            $name = $options[$key] ?? null;
            if ($name !== null && ! is_string($name)) {
                throw new FieldError($key, 'banking.format.column_invalid');
            }
            $name = self::name((string) $name);
            if (mb_strlen($name) > self::MAX_NAME) {
                throw new FieldError($key, 'banking.format.too_long', ['max' => (string) self::MAX_NAME]);
            }
            if ($name !== '') {
                if (in_array(self::match($name), array_map(self::match(...), $columns), true)) {
                    throw new FieldError($key, 'banking.format.column_twice');
                }
                $columns[$key] = $name;
            }
        }
        foreach (['date', 'description'] as $required) {
            if (! isset($columns[$required])) {
                throw new FieldError($required, 'banking.format.column_required');
            }
        }
        $twoColumns = isset($columns['money_in']) || isset($columns['money_out']);
        if (isset($columns['amount']) && $twoColumns) {
            throw new FieldError('amount', 'banking.format.amount_or_two');
        }
        if (! isset($columns['amount']) && ! (isset($columns['money_in']) && isset($columns['money_out']))) {
            throw new FieldError($twoColumns ? (isset($columns['money_in']) ? 'money_out' : 'money_in') : 'amount', 'banking.format.amount_required');
        }

        $dateFormat = $options['date_format'] ?? null;
        if (! in_array($dateFormat, self::DATE_FORMATS, true)) {
            throw new FieldError('date_format', 'banking.format.date_format_invalid');
        }

        $opening = self::cell($options['opening'] ?? null, 'opening');
        $closing = self::cell($options['closing'] ?? null, 'closing');
        if (($opening === null) !== ($closing === null)) {
            throw new FieldError($opening === null ? 'opening' : 'closing', 'banking.format.balances_both');
        }

        $crDr = $options['cr_dr'] ?? false;
        if (! is_bool($crDr)) {
            throw new FieldError('cr_dr', 'banking.format.cr_dr_invalid');
        }
        $delimiter = $options['delimiter'] ?? ',';
        if (! in_array($delimiter, self::DELIMITERS, true)) {
            throw new FieldError('delimiter', 'banking.format.delimiter_invalid');
        }

        return new self($headerRow, $columns, $dateFormat, $opening, $closing, $crDr, $delimiter);
    }

    /**
     * As a bank account's `parser_options` store it.
     *
     * @return array<string, mixed>
     */
    public function options(): array
    {
        return [
            'header_row' => $this->headerRow,
            ...$this->columns,
            'date_format' => $this->dateFormat,
            'opening' => $this->opening,
            'closing' => $this->closing,
            'cr_dr' => $this->crDr,
            'delimiter' => $this->delimiter,
        ];
    }

    /** A header cell or a mapped name as the two are compared: lower case, spaces collapsed, trimmed. */
    public static function match(string $name): string
    {
        return mb_strtolower(self::name($name));
    }

    /** A column name trimmed, its runs of whitespace one space. */
    private static function name(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }

    /**
     * @return array{row: int, col: string}|null
     */
    private static function cell(mixed $cell, string $field): ?array
    {
        if ($cell === null || $cell === '' || $cell === []) {
            return null;
        }
        $row = is_array($cell) ? ($cell['row'] ?? null) : null;
        $col = is_array($cell) ? ($cell['col'] ?? null) : null;
        if (is_string($row) && preg_match('/^\d{1,5}$/D', trim($row)) === 1) {
            $row = (int) trim($row);
        }
        $col = is_string($col) ? strtoupper(trim($col)) : null;
        if (! is_int($row) || $row < 1 || $row > self::MAX_CELL_ROW || $col === null || preg_match('/^[A-Z]{1,3}$/D', $col) !== 1) {
            throw new FieldError($field, 'banking.format.cell_invalid');
        }

        return ['row' => $row, 'col' => $col];
    }

    /** The 0-based index of a column letter: A is 0, AA is 26. */
    public static function columnIndex(string $letter): int
    {
        $index = 0;
        foreach (str_split($letter) as $char) {
            $index = $index * 26 + (ord($char) - 64);
        }

        return $index - 1;
    }
}
