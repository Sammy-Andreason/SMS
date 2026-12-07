<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;
use ZipArchive;

/**
 * Formula cells as Excel saves them (phase C review I4): openspout's writer writes a formula ("=…" cell) with no
 * result, but Excel and LibreOffice save the result beside it (`<f>B2*3</f><v>42000</v>`), which is what an import
 * reads. cacheResults() writes those results into a written .xlsx, in the order the formula cells appear.
 */
final class XlsxFormulas
{
    /** @param  list<int|float|string>  $results  one per formula cell of the first sheet, in order; a string is a text result */
    public static function cacheResults(string $path, array $results): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException("Cannot open {$path}.");
        }
        $sheet = 'xl/worksheets/sheet1.xml';
        $xml = (string) $zip->getFromName($sheet);

        $xml = (string) preg_replace_callback('/<c ([^>]*)><f>(.*?)<\/f><\/c>/s', function (array $cell) use (&$results): string {
            $result = array_shift($results) ?? throw new RuntimeException('More formula cells than results.');

            return is_string($result)
                ? '<c '.$cell[1].' t="str"><f>'.$cell[2].'</f><v>'.htmlspecialchars($result, ENT_XML1).'</v></c>'
                : '<c '.$cell[1].'><f>'.$cell[2].'</f><v>'.$result.'</v></c>';
        }, $xml);
        if ($results !== []) {
            throw new RuntimeException('Fewer formula cells than results.');
        }

        $zip->addFromString($sheet, $xml);
        $zip->close();
    }

    /**
     * Gives every formula cell of the first sheet that has no result an empty one (`<v></v>`), as a writer that does
     * not calculate may save it: openspout reads it as 0, like a formula with none (F2 fix round 2, I-A).
     */
    public static function emptyResults(string $path): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException("Cannot open {$path}.");
        }
        $sheet = 'xl/worksheets/sheet1.xml';
        $xml = (string) preg_replace('/(<c [^>]*><f>.*?<\/f>)(<\/c>)/s', '$1<v></v>$2', (string) $zip->getFromName($sheet), -1, $count);
        if ($count === 0) {
            throw new RuntimeException('No formula cell without a result to give an empty one.');
        }
        $zip->addFromString($sheet, $xml);
        $zip->close();
    }
}
