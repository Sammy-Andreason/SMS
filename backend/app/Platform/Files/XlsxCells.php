<?php

declare(strict_types=1);

namespace App\Platform\Files;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use DOMDocument;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\ErrorCell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use XMLReader;
use ZipArchive;

/**
 * How an uploaded sheet's cells are read as text, for every import (the student import, Task 16; the opening balances
 * import, C15; simplify C15 #1): trimmed text, a whole number without ".0", another number as PHP writes it, a
 * boolean as TRUE or FALSE, a date as Y-m-d; a date column's number cell as an Excel date serial; and a column's
 * letter, by which a header problem names a cell without quoting it. A formula cell is read as the result the
 * spreadsheet saved with it (phase C review I4: an amount typed as `=B2*3`); one saved with no result is refused when
 * the sheet is opened (scan(), through SheetFile), since openspout would read a numeric one as 0.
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

    /** The most cells scan() reads, and the most number cells it keeps, before it refuses the sheet as too large. */
    public const int MAX_CELLS = 2_000_000;

    public const int MAX_NUMBERS = 200_000;

    /** The longest text a number cell may store (`<v>`): far more than any amount; a longer one is refused. */
    public const int MAX_NUMBER_TEXT = 64;

    /** The most parts (zip entries) a workbook may hold; an Excel or LibreOffice file has a dozen or two. */
    public const int MAX_PARTS = 1000;

    /**
     * Reads the workbook's first sheet (the one an import reads) as openspout cannot: streaming, with XMLReader, in
     * bounded memory. Before anything is parsed, every part is inflated once and counted (inflatedSizes(): never the
     * zip's own stated sizes) and refused past its limit or with a DOCTYPE; the first sheet is resolved exactly as
     * openspout resolves it (firstSheet()). Then refused (SheetRefused) on anything it cannot read, past MAX_CELLS or
     * MAX_NUMBERS, a number cell's text past MAX_NUMBER_TEXT (naming it), and the first formula saved with no result
     * or an empty one (an `<f>` and no `<v>`, or a blank `<v>`, unless the formula is of type `str`, whose empty text
     * is a real empty string: openspout reads the others as 0), naming its cell. Only a number cell's text is kept;
     * any other formula result is only checked for being there, however long it is.
     * Returns whether the sheet holds any formula (openspout also reads a text cell that begins with `=` as a formula
     * with no result: in a sheet with no formula, every such cell is text) and each number cell's stored text.
     *
     * @throws SheetRefused
     */
    public static function scan(string $path): SheetScan
    {
        $entry = self::firstSheet($path);
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new XMLReader;

        try {
            if (! @$reader->open('zip://'.$path.'#'.$entry, null, LIBXML_NONET)) {
                throw SheetRefused::unreadable();
            }
            [$formulas, $numbers] = self::scanSheet($reader);
            if (libxml_get_errors() !== []) {
                throw SheetRefused::unreadable();
            }

            return new SheetScan($formulas, $numbers);
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * @return array{bool, array<string, string>}
     */
    private static function scanSheet(XMLReader $reader): array
    {
        $formulas = false;
        $numbers = [];
        $cells = 0;
        $row = 0;
        $column = -1;
        $cell = null;
        while (true) {
            $read = @$reader->read();
            if (! $read) {
                break;
            }
            if ($reader->nodeType === XMLReader::DOC_TYPE) {
                throw SheetRefused::unreadable();
            }
            if ($reader->nodeType === XMLReader::ELEMENT) {
                $name = $reader->localName;
                if ($name === 'row') {
                    $row = ctype_digit((string) $reader->getAttribute('r')) ? (int) $reader->getAttribute('r') : $row + 1;
                    $column = -1;
                } elseif ($name === 'c') {
                    if (++$cells > self::MAX_CELLS) {
                        throw SheetRefused::tooLarge();
                    }
                    $ref = (string) $reader->getAttribute('r');
                    $column = preg_match('/^([A-Z]{1,3})\d+$/D', $ref, $m) === 1 ? self::index($m[1]) : $column + 1;
                    $cell = $reader->isEmptyElement ? null : ['ref' => self::letter($column).$row, 'type' => (string) $reader->getAttribute('t'), 'f' => false, 'v' => null];
                } elseif ($cell !== null && $name === 'f') {
                    $formulas = true;
                    $cell['f'] = true;
                } elseif ($cell !== null && $name === 'v') {
                    // Only a number cell's text is kept, and capped; any other result is only checked for being there.
                    $cell['v'] = $reader->isEmptyElement ? '' : (in_array($cell['type'], ['', 'n'], true) ? self::shortText($reader, $cell['ref']) : self::presence($reader));
                }
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'c' && $cell !== null) {
                if ($cell['f'] && trim((string) $cell['v']) === '' && $cell['type'] !== 'str') {
                    throw SheetRefused::formulaUnsaved($cell['ref']);
                }
                if ($cell['v'] !== null && in_array($cell['type'], ['', 'n'], true)) {
                    if (count($numbers) === self::MAX_NUMBERS) {
                        throw SheetRefused::tooLarge();
                    }
                    $numbers[$cell['ref']] = trim($cell['v']);
                }
                $cell = null;
            }
        }

        return [$formulas, $numbers];
    }

    /**
     * The text of a number cell's `<v>` element the reader is on, read node by node; refused, naming the cell, once it
     * passes MAX_NUMBER_TEXT bytes
     * (only the cell's own text nodes are ever held, and libxml limits each to 10 MB).
     */
    private static function shortText(XMLReader $reader, string $ref): string
    {
        $text = '';
        $depth = $reader->depth;
        while (@$reader->read() && $reader->depth > $depth) {
            if (in_array($reader->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::WHITESPACE, XMLReader::SIGNIFICANT_WHITESPACE], true)) {
                $text .= $reader->value;
                if (strlen($text) > self::MAX_NUMBER_TEXT) {
                    throw SheetRefused::numberTooLong($ref);
                }
            }
        }

        return $text;
    }

    /**
     * Whether the `<v>` element the reader is on holds any text but spaces ('x' when it does, '' when not), keeping
     * none of it: a text or boolean formula's result, whose length is not the scan's to judge.
     */
    private static function presence(XMLReader $reader): string
    {
        $seen = '';
        $depth = $reader->depth;
        while (@$reader->read() && $reader->depth > $depth) {
            if ($seen === '' && in_array($reader->nodeType, [XMLReader::TEXT, XMLReader::CDATA], true) && trim($reader->value) !== '') {
                $seen = 'x';
            }
        }

        return $seen;
    }

    /**
     * The zip entry of the workbook's first sheet, resolved exactly as openspout resolves it (SheetManager): the first
     * element named `sheet` (any prefix, as openspout matches the local name) of `xl/workbook.xml` by its literal
     * `r:id` attribute, and the relationship with that `Id` in `xl/_rels/workbook.xml.rels`, its target under `/xl/`.
     * Refused where the two could differ or the file is not a workbook that says so: no `sheet` element or no literal
     * `r:id`, not exactly one relationship with the id, a target that leaves `xl/`. Every part is first inflated and
     * counted (inflatedSizes()); the sheet may be up to files.sheet_xml_max_bytes and any other part (the shared
     * strings among them) up to files.sheet_part_max_bytes, as they really inflate.
     *
     * @throws SheetRefused
     */
    private static function firstSheet(string $path): string
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw SheetRefused::unreadable();
        }

        try {
            $sizes = self::inflatedSizes($zip);
            $workbook = self::smallXml($zip, 'xl/workbook.xml', $sizes);
            $rels = self::smallXml($zip, 'xl/_rels/workbook.xml.rels', $sizes);
            $sheets = $workbook->getElementsByTagNameNS('*', 'sheet');
            $first = $sheets->item(0);
            if ($first === null || ! $first->hasAttribute('r:id')) {
                throw SheetRefused::unreadable();
            }
            $id = $first->getAttribute('r:id');
            $targets = [];
            foreach ($rels->getElementsByTagNameNS('*', 'Relationship') as $relationship) {
                if ($relationship->getAttribute('Id') === $id) {
                    $targets[] = $relationship->getAttribute('Target');
                }
            }
            $target = count($targets) === 1 ? $targets[0] : null;
            if ($target === null || str_contains($target, '..') || (str_starts_with($target, '/') && ! str_starts_with($target, '/xl/'))) {
                throw SheetRefused::unreadable();
            }
            $entry = str_starts_with($target, '/xl/') ? substr($target, 1) : 'xl/'.$target;
            if ($zip->locateName($entry) === false) {
                throw SheetRefused::unreadable();
            }
            self::refuseLargeParts($sizes, $entry);

            return $entry;
        } finally {
            $zip->close();
        }
    }

    /**
     * Refuses the workbook when $sheet, or any other part, is larger unzipped than its limit, by what each part really
     * inflated to.
     *
     * @param  array<string, int>  $sizes
     */
    private static function refuseLargeParts(array $sizes, string $sheet): void
    {
        $partMax = config()->integer('files.sheet_part_max_bytes');
        foreach ($sizes as $name => $size) {
            if ($name !== $sheet && $size > $partMax) {
                throw SheetRefused::tooLarge();
            }
        }
    }

    /**
     * What every part of the workbook really inflates to, by name, never what the zip states (a crafted file can state
     * 1,000 bytes for a part that inflates to a gigabyte, and openspout keeps the shared strings in memory). Each part
     * is streamed in 64 KB chunks and counted; refused as too large past files.sheet_xml_max_bytes for one part, past
     * twice that for all of them, or past MAX_PARTS parts; refused as unreadable when a part cannot be read or declares
     * a DOCTYPE (`<!DOCTYPE` anywhere in it: in XML text a `<` is always escaped, so only markup carries it).
     *
     * @return array<string, int>
     *
     * @throws SheetRefused
     */
    private static function inflatedSizes(ZipArchive $zip): array
    {
        $partMax = config()->integer('files.sheet_xml_max_bytes');
        $totalMax = 2 * $partMax;
        if ($zip->numFiles > self::MAX_PARTS) {
            throw SheetRefused::tooLarge();
        }
        $sizes = [];
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $stream = $name === false ? false : $zip->getStream($name);
            if (! is_string($name) || ! is_resource($stream)) {
                throw SheetRefused::unreadable();
            }
            $size = 0;
            $tail = '';
            try {
                while (! feof($stream)) {
                    $chunk = fread($stream, 65536);
                    if ($chunk === false) {
                        throw SheetRefused::unreadable();
                    }
                    $size += strlen($chunk);
                    $total += strlen($chunk);
                    if ($size > $partMax || $total > $totalMax) {
                        throw SheetRefused::tooLarge();
                    }
                    if (stripos($tail.$chunk, '<!DOCTYPE') !== false) {
                        throw SheetRefused::unreadable();
                    }
                    $tail = substr($chunk, -16);
                }
            } finally {
                fclose($stream);
            }
            $sizes[$name] = $size;
        }

        return $sizes;
    }

    /**
     * One of the workbook's small parts (at most 1 MB, as it really inflates) as a DOM; refused when missing, larger,
     * not XML or with a DOCTYPE.
     *
     * @param  array<string, int>  $sizes
     */
    private static function smallXml(ZipArchive $zip, string $name, array $sizes): DOMDocument
    {
        if (($sizes[$name] ?? PHP_INT_MAX) > 1024 * 1024) {
            throw SheetRefused::unreadable();
        }
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            if (! $dom->loadXML((string) $zip->getFromName($name), LIBXML_NONET) || $dom->doctype !== null) {
                throw SheetRefused::unreadable();
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $dom;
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

    /** The 0-based column index of a spreadsheet letter: A is 0, AA is 26 (letter()'s inverse). */
    public static function index(string $letter): int
    {
        $index = 0;
        foreach (str_split(strtoupper($letter)) as $char) {
            $index = $index * 26 + (ord($char) - 64);
        }

        return $index - 1;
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
