<?php

declare(strict_types=1);

use App\Platform\Files\SheetRefused;
use App\Platform\Files\XlsxCells;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Support\XlsxFormulas;

/*
 * What the first sheet of a workbook holds that openspout cannot tell (XlsxCells::scan(), plan F2 fix round 1, I1):
 * whether it has any formula and each number cell's text as stored; refused (SheetRefused) at the first formula saved
 * with no result. Read streaming (XMLReader), in about constant memory, and refused on anything it cannot read.
 */

/**
 * A workbook of $rows; with $results, the formulas' saved results (XlsxFormulas); with $second, a second sheet.
 *
 * @param  list<list<string|int|float|null>>  $rows
 * @param  list<int|float|string>|null  $results
 * @param  list<list<string|int|float|null>>|null  $second
 */
function xcWorkbook(array $rows, ?array $results = null, ?array $second = null): string
{
    $path = tempnam(sys_get_temp_dir(), 'xc-').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($path);
    foreach ($rows as $row) {
        $writer->addRow(Row::fromValues($row));
    }
    if ($second !== null) {
        $writer->addNewSheetAndMakeItCurrent();
        foreach ($second as $row) {
            $writer->addRow(Row::fromValues($row));
        }
    }
    $writer->close();
    if ($results !== null) {
        XlsxFormulas::cacheResults($path, $results);
    }

    return $path;
}

/** The cell scan() refuses as a formula saved with no result, or '' when it does not. */
function xcUnsaved(string $path): string
{
    try {
        XlsxCells::scan($path);
    } catch (SheetRefused $refused) {
        return $refused->reason === SheetRefused::FORMULA_UNSAVED ? (string) $refused->cell : $refused->reason;
    }

    return '';
}

/** Replaces $from by $to in the first sheet's XML of the workbook at $path. */
function xcRewrite(string $path, string $from, string $to): void
{
    $zip = new ZipArchive;
    $zip->open($path);
    $zip->addFromString('xl/worksheets/sheet1.xml', str_replace($from, $to, (string) $zip->getFromName('xl/worksheets/sheet1.xml')));
    $zip->close();
}

it('finds no formula in a workbook of values, and keeps each number as stored', function (): void {
    $path = xcWorkbook([['Date', 'Amount'], ['02/11/2026', 100.5]]);
    xcRewrite($path, '<v>100.5</v>', '<v>100.0000000000000001</v>');

    $scan = XlsxCells::scan($path);
    expect($scan->formulas)->toBeFalse()
        ->and($scan->number('B2'))->toBe('100.0000000000000001')
        ->and($scan->number('A2'))->toBeNull();
    @unlink($path);
});

it('finds formulas saved with their results, and names the first one saved with none', function (): void {
    $saved = xcWorkbook([['Amount', 'Twice'], [100, '=A2*2']], [200]);
    $unsaved = xcWorkbook([['Amount', 'Twice'], [100, 50], [7, '=A3*2']]);

    expect(XlsxCells::scan($saved)->formulas)->toBeTrue()
        ->and(xcUnsaved($saved))->toBe('')
        ->and(XlsxCells::scan($saved)->number('B2'))->toBe('200')
        ->and(xcUnsaved($unsaved))->toBe('B3');
    @unlink($saved);
    @unlink($unsaved);
});

it('reads only the first sheet', function (): void {
    $path = xcWorkbook([['Amount'], [100]], second: [['Total'], ['=A9*2']]);

    expect(XlsxCells::scan($path)->formulas)->toBeFalse()
        ->and(xcUnsaved($path))->toBe('');
    @unlink($path);
});

it('finds a formula saved with no result beside a very large cell, in little memory (review I1)', function (): void {
    // A header cell of 8 MB of text, then a balance formula saved with no result.
    $path = xcWorkbook([['Big', 'Balance'], ['x', '=A2*1']]);
    $zip = new ZipArchive;
    $zip->open($path);
    $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('<t>Big</t>', '<t>'.str_repeat('B', 8 * 1024 * 1024).'</t>', $xml));
    $zip->close();

    memory_reset_peak_usage();
    $before = memory_get_usage();
    $unsaved = xcUnsaved($path);

    expect($unsaved)->toBe('B2')
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(48 * 1024 * 1024);
    @unlink($path);
});

it('scans a sheet of very many cells in about constant memory', function (): void {
    $rows = [];
    for ($i = 1; $i <= 20000; $i++) {
        $rows[] = ['02/11/2026', 'Line '.$i, $i, 1.25];
    }
    $path = xcWorkbook($rows);

    memory_reset_peak_usage();
    $before = memory_get_usage();
    $scan = XlsxCells::scan($path);

    expect($scan->formulas)->toBeFalse()
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(48 * 1024 * 1024);
    @unlink($path);
});

it('refuses in words a workbook it cannot read, never reading it as having no formula', function (string $what): void {
    $path = xcWorkbook([['Amount'], [100]]);
    if ($what === 'broken XML') {
        xcRewrite($path, '</sheetData>', '<c r="A9"><f>A1</sheetData>');
    } elseif ($what === 'no workbook part') {
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->deleteName('xl/workbook.xml');
        $zip->close();
    } else {
        file_put_contents($path, 'not a workbook');
    }

    expect(fn () => XlsxCells::scan($path))->toThrow(SheetRefused::class);
    @unlink($path);
})->with(['broken XML', 'no workbook part', 'not a zip']);
