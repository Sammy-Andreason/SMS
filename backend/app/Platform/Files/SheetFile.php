<?php

declare(strict_types=1);

namespace App\Platform\Files;

use Generator;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Options as XlsxOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Throwable;

/**
 * An uploaded sheet opened for an import (the student import, the opening balances import, a bank statement): the
 * first sheet of an .xlsx, first scanned (XlsxCells::scan(): refused when it holds a formula saved with no result,
 * which openspout would read as 0), or a CSV with the given separator; its rows by their sheet row number (empty rows
 * kept, so the number is the one the spreadsheet shows). Anything openspout cannot open or read part-way is refused
 * as SheetRefused::unreadable(); what the caller throws while it reads the rows is left to it. close() when done.
 */
final class SheetFile
{
    private function __construct(private readonly XlsxReader|CsvReader $reader, public readonly ?SheetScan $scan) {}

    /** @throws SheetRefused */
    public static function open(string $path, bool $xlsx, string $delimiter = ','): self
    {
        $scan = $xlsx ? XlsxCells::scan($path) : null;
        $reader = $xlsx
            ? new XlsxReader(new XlsxOptions(SHOULD_PRESERVE_EMPTY_ROWS: true))
            : new CsvReader(new CsvOptions(SHOULD_PRESERVE_EMPTY_ROWS: true, FIELD_DELIMITER: $delimiter));

        try {
            $reader->open($path);
        } catch (Throwable) {
            throw SheetRefused::unreadable();
        }

        return new self($reader, $scan);
    }

    /**
     * The first sheet's rows, sheet row number => row.
     *
     * @return Generator<int, Row>
     *
     * @throws SheetRefused
     */
    public function rows(): Generator
    {
        try {
            foreach ($this->reader->getSheetIterator() as $sheet) {
                // Empty rows are kept, so counting them gives the sheet's own row number.
                $number = 0;
                foreach ($sheet->getRowIterator() as $row) {
                    yield ++$number => $row;
                }

                return;
            }
        } catch (Throwable) {
            // openspout throws for a file it cannot read part-way (bad XML, a broken zip, no sheet).
            throw SheetRefused::unreadable();
        }
    }

    public function close(): void
    {
        $this->reader->close();
    }
}
