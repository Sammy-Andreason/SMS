<?php

declare(strict_types=1);

namespace App\Modules\Banking\Parsers;

use App\Modules\Banking\BalanceSign;
use App\Platform\Files\XlsxBytes;
use App\Platform\Files\XlsxCells;
use App\Platform\Http\FieldError;
use App\Platform\Money\InvalidAmount;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Options as XlsxOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Throwable;

/**
 * The generic statement reader (design 3.10 "Parsers", D44, T13; key `mapped`): a CSV file or the first sheet of an
 * .xlsx workbook, read with the column map the accountant saved for the bank account (MappedFormat). Every cell is
 * data: a CSV cell is its text as written (one that begins with `=`, `+`, `-` or `@` too); a workbook's formula cell
 * is read as the result the spreadsheet saved with it, and one saved with none (or an error) is refused. A workbook
 * with no formula at all reads a text cell that begins with `=` as that text (XlsxCells::formulas()), and a formula
 * saved with no result anywhere in the workbook refuses the file at its cell.
 *
 * The header row must name every mapped column; each later row not wholly blank (and not the opening or closing
 * balance's row) is a line. Refused in words with its row (StatementRefused): a column missing from the header or
 * named twice, a date that is blank or does not read with the saved date format exactly (never guessed: 31/02 is no
 * date), an amount that is not an amount (more than two decimals, letters, a sign in an unsigned column), both or
 * neither of money in and money out, a balance cell missing, text that is not UTF-8, a file with no lines, more than
 * MAX_LINES lines. Amounts are read from their text to chhetrum exactly (Money::parse: thousands or lakh grouping);
 * a signed column reads a leading `-` as money out, and with `cr_dr` a trailing Cr or Dr. No float is ever worked.
 */
final readonly class MappedParser implements StatementParser
{
    public const string KEY = 'mapped';

    /** The most lines one statement may hold. */
    public const int MAX_LINES = 5000;

    /** The most rows read before a file is refused as too long (blank rows included). */
    public const int MAX_ROWS = 100_000;

    public const int MAX_DESCRIPTION = 500;

    public const int MAX_REFERENCE = 100;

    public function key(): string
    {
        return self::KEY;
    }

    public function parse(string $path, string $mime, array $options): ParsedStatement
    {
        try {
            $format = MappedFormat::from($options);
        } catch (FieldError) {
            throw new StatementRefused(0, 'banking.statement.format_missing');
        }

        $xlsx = $mime === XlsxBytes::MIME;
        // A text cell that begins with `=` reads as a formula with no result: in a workbook with no formula, it is text.
        $formulas = $xlsx ? XlsxCells::formulas($path) : ['formulas' => false, 'unsaved' => null];
        if ($formulas['unsaved'] !== null && preg_match('/^(?<col>[A-Z]+)(?<row>\d+)$/D', $formulas['unsaved'], $cell) === 1) {
            throw new StatementRefused((int) $cell['row'], 'banking.statement.formula_unsaved', ['column' => $cell['col']]);
        }
        $formulasAreText = $xlsx && ! $formulas['formulas'];
        $reader = $xlsx
            ? new XlsxReader(new XlsxOptions(SHOULD_PRESERVE_EMPTY_ROWS: true))
            : new CsvReader(new CsvOptions(SHOULD_PRESERVE_EMPTY_ROWS: true, FIELD_DELIMITER: $format->delimiter));

        try {
            $reader->open($path);
        } catch (Throwable) {
            throw new StatementRefused(0, 'banking.statement.unreadable');
        }

        try {
            return $this->read($reader, $format, $xlsx, $formulasAreText);
        } catch (StatementRefused $refused) {
            throw $refused;
        } catch (Throwable) {
            // openspout throws for a file it cannot read part-way (bad XML, a broken zip).
            throw new StatementRefused(0, 'banking.statement.unreadable');
        } finally {
            $reader->close();
        }
    }

    private function read(XlsxReader|CsvReader $reader, MappedFormat $format, bool $xlsx, bool $formulasAreText): ParsedStatement
    {
        $balanceRows = array_filter([$format->opening['row'] ?? null, $format->closing['row'] ?? null]);
        $header = null;
        $balances = ['opening' => null, 'closing' => null];
        $lines = [];
        $row = 0;

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $sheetRow) {
                $row++;
                if ($row > self::MAX_ROWS) {
                    throw new StatementRefused($row, 'banking.statement.too_many_rows', ['max' => (string) self::MAX_ROWS]);
                }
                $cells = array_map(fn (Cell $cell): array => self::cell($cell, $xlsx, $formulasAreText), array_values($sheetRow->cells));
                foreach (['opening' => $format->opening, 'closing' => $format->closing] as $which => $at) {
                    if ($at !== null && $at['row'] === $row) {
                        $balances[$which] = $cells[MappedFormat::columnIndex($at['col'])] ?? null;
                    }
                }
                if ($row < $format->headerRow) {
                    continue;
                }
                if ($row === $format->headerRow) {
                    $header = self::header($cells, $format, $row);

                    continue;
                }
                if (in_array($row, $balanceRows, true) || implode('', array_column($cells, 'text')) === '') {
                    continue;
                }
                if (count($lines) === self::MAX_LINES) {
                    throw new StatementRefused($row, 'banking.statement.too_many_lines', ['max' => (string) self::MAX_LINES]);
                }
                $lines[] = $this->line($cells, $header ?? [], $format, $row);
            }

            break; // the first sheet only
        }

        if ($header === null || $lines === []) {
            throw new StatementRefused(0, 'banking.statement.empty');
        }

        [$opening, $openingSign, $closing, $closingSign] = [null, null, null, null];
        if ($format->opening !== null && $format->closing !== null) {
            [$opening, $openingSign] = $this->balance($balances['opening'], $format->opening, $format);
            [$closing, $closingSign] = $this->balance($balances['closing'], $format->closing, $format);
        }
        $dates = array_map(fn (ParsedLine $line): string => $line->date->toDateString(), $lines);

        return new ParsedStatement(CarbonImmutable::parse(min($dates)), CarbonImmutable::parse(max($dates)), $opening, $openingSign, $closing, $closingSign, $lines);
    }

    /**
     * A cell as the reader takes it: its text, its date when the spreadsheet typed it as one, and whether it is a
     * formula saved with no result.
     *
     * @return array{text: string, date: string|null, unsaved: bool}
     */
    private static function cell(Cell $cell, bool $xlsx, bool $formulasAreText): array
    {
        if (! $xlsx) {
            // A CSV cell is text as written; openspout would take one beginning with `=` as a formula.
            $value = $cell->getValue();

            return ['text' => trim(is_scalar($value) ? (string) $value : ''), 'date' => null, 'unsaved' => false];
        }
        $text = XlsxCells::text($cell);

        return ['text' => $text, 'date' => XlsxCells::isDate($cell) ? $text : null, 'unsaved' => ! $formulasAreText && XlsxCells::unsaved($cell)];
    }

    /**
     * Each mapped column's index in the header row.
     *
     * @param  list<array{text: string, date: string|null, unsaved: bool}>  $cells
     * @return array<string, int>
     */
    private static function header(array $cells, MappedFormat $format, int $row): array
    {
        $found = [];
        foreach ($cells as $index => $cell) {
            $found[MappedFormat::match($cell['text'])][] = $index;
        }

        $header = [];
        foreach ($format->columns as $key => $name) {
            $at = $found[MappedFormat::match($name)] ?? [];
            if (count($at) !== 1) {
                throw new StatementRefused($row, $at === [] ? 'banking.statement.column_missing' : 'banking.statement.column_twice', ['column' => $name]);
            }
            $header[$key] = $at[0];
        }

        return $header;
    }

    /**
     * @param  list<array{text: string, date: string|null, unsaved: bool}>  $cells
     * @param  array<string, int>  $header
     */
    private function line(array $cells, array $header, MappedFormat $format, int $row): ParsedLine
    {
        $text = [];
        foreach ($header as $key => $index) {
            $cell = $cells[$index] ?? ['text' => '', 'date' => null, 'unsaved' => false];
            $letter = XlsxCells::letter($index);
            if ($cell['unsaved']) {
                throw new StatementRefused($row, 'banking.statement.formula_unsaved', ['column' => $letter]);
            }
            if (! mb_check_encoding($cell['text'], 'UTF-8')) {
                throw new StatementRefused($row, 'banking.statement.not_utf8', ['column' => $letter]);
            }
            $text[$key] = $cell;
        }

        $date = $this->date($text['date'], $format, $row, XlsxCells::letter($header['date']));
        $description = $text['description']['text'];
        if (mb_strlen($description) > self::MAX_DESCRIPTION) {
            throw new StatementRefused($row, 'banking.statement.too_long', ['column' => XlsxCells::letter($header['description']), 'max' => (string) self::MAX_DESCRIPTION]);
        }
        $reference = isset($text['reference']) && $text['reference']['text'] !== '' ? $text['reference']['text'] : null;
        if ($reference !== null && mb_strlen($reference) > self::MAX_REFERENCE) {
            throw new StatementRefused($row, 'banking.statement.too_long', ['column' => XlsxCells::letter($header['reference']), 'max' => (string) self::MAX_REFERENCE]);
        }

        if (isset($header['amount'])) {
            $amount = $this->amount($text['amount']['text'], true, $format, $row, XlsxCells::letter($header['amount']));
            if ($amount === null || $amount->isZero()) {
                throw new StatementRefused($row, 'banking.statement.amount_neither');
            }
            [$in, $out] = $amount->chhetrum > 0 ? [$amount, Money::zero()] : [Money::zero(), $amount->abs()];
        } else {
            $in = $this->amount($text['money_in']['text'], false, $format, $row, XlsxCells::letter($header['money_in'])) ?? Money::zero();
            $out = $this->amount($text['money_out']['text'], false, $format, $row, XlsxCells::letter($header['money_out'])) ?? Money::zero();
            if ($in->isPositive() === $out->isPositive()) {
                throw new StatementRefused($row, $in->isPositive() ? 'banking.statement.amount_both' : 'banking.statement.amount_neither');
            }
        }
        $balance = isset($header['balance']) ? $this->amount($text['balance']['text'], true, $format, $row, XlsxCells::letter($header['balance'])) : null;

        return new ParsedLine($date, $description, $reference, $in, $out, $balance);
    }

    /**
     * @param  array{text: string, date: string|null, unsaved: bool}  $cell
     */
    private function date(array $cell, MappedFormat $format, int $row, string $letter): CarbonImmutable
    {
        if ($cell['date'] !== null) {
            return CarbonImmutable::parse($cell['date']);
        }
        if ($cell['text'] === '') {
            throw new StatementRefused($row, 'banking.statement.date_missing', ['column' => $letter]);
        }

        return self::dateOf($cell['text'], $format->dateFormat)
            ?? throw new StatementRefused($row, 'banking.statement.date_unreadable', ['column' => $letter, 'example' => self::example($format->dateFormat)]);
    }

    /**
     * $text read with $format exactly: the whole text, a real day (31/02 is none, never rolled into March), and the
     * date written back the same way (letters' case aside). Null otherwise.
     */
    public static function dateOf(string $text, string $format): ?CarbonImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!'.$format, $text, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || strcasecmp($date->format($format), $text) !== 0) {
            return null;
        }
        $year = (int) $date->format('Y');

        return $year < 2000 || $year > 2100 ? null : CarbonImmutable::parse($date->format('Y-m-d'));
    }

    /** 31 January 2026 as $format writes it, for a message and the format screen. */
    public static function example(string $format): string
    {
        return (new DateTimeImmutable('2026-01-31'))->format($format);
    }

    /**
     * The amount in $text, null when blank: signed (below nothing for a leading `-`, or a trailing Dr with `cr_dr`)
     * when $signed, else refused with any sign.
     */
    private function amount(string $text, bool $signed, MappedFormat $format, int $row, string $letter): ?Money
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        $negative = false;
        $marked = false;
        if ($format->crDr && preg_match('/^(?<amount>.*?)\s*(?<mark>cr|dr)\.?$/iD', $text, $parts) === 1) {
            $text = $parts['amount'];
            $negative = strtolower($parts['mark']) === 'dr';
            $marked = true;
        }
        if (! $marked && ($text[0] === '-' || $text[0] === '+')) {
            $negative = $text[0] === '-';
            $text = substr($text, 1);
            $marked = true;
        }
        if ($marked && ! $signed) {
            throw new StatementRefused($row, 'banking.statement.amount_signed', ['column' => $letter]);
        }

        try {
            $amount = Money::parse($text);
        } catch (InvalidAmount) {
            throw new StatementRefused($row, 'banking.statement.amount_unreadable', ['column' => $letter]);
        }

        return $negative ? Money::zero()->minusAllowingNegative($amount) : $amount;
    }

    /**
     * The balance in a cell the format names, its size and its sign.
     *
     * @param  array{text: string, date: string|null, unsaved: bool}|null  $cell
     * @param  array{row: int, col: string}  $at
     * @return array{Money, BalanceSign}
     */
    private function balance(?array $cell, array $at, MappedFormat $format): array
    {
        $name = $at['col'].$at['row'];
        if ($cell === null || $cell['text'] === '') {
            throw new StatementRefused($at['row'], 'banking.statement.balance_missing', ['cell' => $name]);
        }
        if ($cell['unsaved']) {
            throw new StatementRefused($at['row'], 'banking.statement.formula_unsaved', ['column' => $at['col']]);
        }
        $signed = $this->amount($cell['text'], true, $format, $at['row'], $at['col']) ?? Money::zero();

        return [$signed->abs(), BalanceSign::of($signed)];
    }
}
