<?php

declare(strict_types=1);

use App\Platform\Files\XlsxCells;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Support\XlsxFormulas;

/*
 * What a workbook holds in formulas (XlsxCells::formulas(), plan F2), read from its sheet XML as openspout cannot
 * tell: whether there is any formula, and the first one saved with no result.
 */

/**
 * A workbook of $rows; with $results, the formulas' saved results (XlsxFormulas).
 *
 * @param  list<list<string|int|null>>  $rows
 * @param  list<int|float|string>|null  $results
 */
function xcWorkbook(array $rows, ?array $results = null): string
{
    $path = tempnam(sys_get_temp_dir(), 'xc-').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($path);
    foreach ($rows as $row) {
        $writer->addRow(Row::fromValues($row));
    }
    $writer->close();
    if ($results !== null) {
        XlsxFormulas::cacheResults($path, $results);
    }

    return $path;
}

it('finds no formula in a workbook of values, and none in a file that is not a workbook', function (): void {
    $path = xcWorkbook([['Date', 'Amount'], ['02/11/2026', 100]]);
    $text = tempnam(sys_get_temp_dir(), 'xc-');
    file_put_contents($text, 'not a workbook');

    expect(XlsxCells::formulas($path))->toBe(['formulas' => false, 'unsaved' => null])
        ->and(XlsxCells::formulas($text))->toBe(['formulas' => false, 'unsaved' => null]);
    @unlink($path);
    @unlink($text);
});

it('finds formulas saved with their results, and names the first one saved with none', function (): void {
    $saved = xcWorkbook([['Amount', 'Twice'], [100, '=A2*2']], [200]);
    $unsaved = xcWorkbook([['Amount', 'Twice'], [100, 50], [7, '=A3*2']]);

    expect(XlsxCells::formulas($saved))->toBe(['formulas' => true, 'unsaved' => null])
        ->and(XlsxCells::formulas($unsaved))->toBe(['formulas' => true, 'unsaved' => 'B3']);
    @unlink($saved);
    @unlink($unsaved);
});
