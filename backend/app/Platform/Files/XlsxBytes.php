<?php

declare(strict_types=1);

namespace App\Platform\Files;

use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;

/**
 * An .xlsx workbook made in memory's place: openspout's streaming writer writes to a temporary file, which is read
 * back and removed, so the rows are never all held at once while it is written. Used by the report export and the
 * student import's template.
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
}
