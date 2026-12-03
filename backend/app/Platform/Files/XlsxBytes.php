<?php

declare(strict_types=1);

namespace App\Platform\Files;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * An .xlsx workbook made in memory's place: openspout's streaming writer writes to a temporary file, which is read
 * back and removed, so the rows are never all held at once while it is written. Used by the report export and the
 * import templates.
 */
final class XlsxBytes
{
    public const string MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /**
     * The workbook's bytes once $rows has added its rows to the open writer.
     *
     * @param  callable(Writer): void  $rows
     */
    public static function build(callable $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx-');
        $path = is_string($path) ? $path : throw new RuntimeException('Could not create a temporary file for the workbook.');

        try {
            $writer = new Writer;
            $writer->openToFile($path);
            $rows($writer);
            $writer->close();

            $bytes = file_get_contents($path);

            return is_string($bytes) ? $bytes : throw new RuntimeException('Could not read the workbook back.');
        } finally {
            @unlink($path);
        }
    }

    /**
     * An import template for download: a workbook of the header row alone, $columns in bold, named $filename.
     *
     * @param  list<string>  $columns
     */
    public static function template(string $filename, array $columns): StreamedResponse
    {
        $bytes = self::build(function (Writer $writer) use ($columns): void {
            $writer->addRow(Row::fromValuesWithStyle($columns, (new Style)->withFontBold(true)));
        });

        return response()->streamDownload(function () use ($bytes): void {
            echo $bytes;
        }, $filename, ['Content-Type' => self::MIME]);
    }
}
