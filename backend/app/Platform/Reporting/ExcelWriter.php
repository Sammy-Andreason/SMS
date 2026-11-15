<?php

declare(strict_types=1);

namespace App\Platform\Reporting;

use App\Platform\Money\Money;
use App\Platform\Reporting\Contracts\Report;
use App\Platform\Ui\Table\Column;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\BooleanCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;

/**
 * A report as an Excel workbook (fees design 8.2): one sheet, a bold header row of the column labels, then a row per
 * report row, written with openspout's streaming writer to a temporary file, so the rows are never all in memory.
 * Returns the workbook's bytes.
 *
 * A Money cell is a number in ngultrum (14000.5), shown with two decimals and grouped thousands, never the text
 * "Nu. 14,000.50", so a sum over the column works. Text is always a text cell, even one starting with "=": an export
 * never carries a formula someone typed into a name.
 */
final class ExcelWriter
{
    /** The number format of a money cell. */
    public const string MONEY_FORMAT = '#,##0.00';

    /**
     * @param  array<string, mixed>  $params
     */
    public function write(Report $report, array $params): string
    {
        $path = tempnam(sys_get_temp_dir(), 'report-');
        $path = is_string($path) ? $path : throw new RuntimeException('Could not create a temporary file for the export.');

        try {
            $columns = $report->columns();
            $money = (new Style)->withFormat(self::MONEY_FORMAT);

            $writer = new Writer;
            $writer->openToFile($path);
            $writer->addRow(Row::fromValuesWithStyle(
                array_map(fn (Column $column): string => __($column->labelKey), $columns),
                (new Style)->withFontBold(true),
            ));

            foreach ($report->rows($params) as $row) {
                $writer->addRow(new Row(array_map(fn (Column $column): Cell => self::cell($row[$column->key] ?? null, $money), $columns)));
            }

            $writer->close();

            $bytes = file_get_contents($path);

            return is_string($bytes) ? $bytes : throw new RuntimeException('Could not read the export back.');
        } finally {
            @unlink($path);
        }
    }

    /** @param  scalar|Money|null  $value */
    private static function cell(mixed $value, Style $money): Cell
    {
        return match (true) {
            $value instanceof Money => new NumericCell((float) $value->formatPlain(), $money),
            is_int($value), is_float($value) => new NumericCell($value),
            is_bool($value) => new BooleanCell($value),
            $value === null, $value === '' => new EmptyCell(null),
            default => new StringCell((string) $value),
        };
    }
}
