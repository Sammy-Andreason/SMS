<?php

declare(strict_types=1);

use App\Platform\Reporting\ExcelWriter;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Tenancy\Models\School;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Fixtures\Reports\FixtureReport;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;

beforeEach(function (): void {
    Fixtures::enable();
});

afterEach(function (): void {
    ActsInSchool::none();
});

/**
 * The first sheet's cells, row by row.
 *
 * @return list<list<Cell>>
 */
function sheetCells(string $bytes): array
{
    $path = (string) tempnam(sys_get_temp_dir(), 'excel-test-');
    file_put_contents($path, $bytes);

    try {
        $reader = new Reader;
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = array_values($row->cells);
            }
            break;
        }
        $reader->close();

        return $rows;
    } finally {
        @unlink($path);
    }
}

/** A file of the xlsx archive, as text. */
function xlsxPart(string $bytes, string $name): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'excel-test-');
    file_put_contents($path, $bytes);

    try {
        $zip = new ZipArchive;
        $zip->open($path);
        $part = $zip->getFromName($name);
        $zip->close();

        return is_string($part) ? $part : '';
    } finally {
        @unlink($path);
    }
}

it('exports a table to Excel with numeric amounts', function (): void {
    ActsInSchool::as(School::factory()->create());
    $report = app(ReportRegistry::class)->get(FixtureReport::KEY);

    $bytes = app(ExcelWriter::class)->write($report, ['count' => 3]);

    $rows = sheetCells($bytes);
    expect($rows)->toHaveCount(4)
        ->and(array_map(fn (Cell $cell): mixed => $cell->getValue(), $rows[0]))->toBe(['fixture.report.name', 'fixture.report.amount', 'fixture.report.count', 'fixture.report.note']);

    // Nu. 14,000.50 is the number 14000.5 in ngultrum, not the text "Nu. 14,000.50"; Nu. 42,001.50 likewise.
    expect($rows[1][1])->toBeInstanceOf(NumericCell::class)
        ->and($rows[1][1]->getValue())->toEqual(14000.5)
        ->and($rows[3][1]->getValue())->toEqual(42001.5)
        ->and($rows[2][2])->toBeInstanceOf(NumericCell::class)
        ->and($rows[2][2]->getValue())->toEqual(2);

    // Text that looks like a formula stays text: an export never runs what a person typed. (openspout's reader
    // turns any text starting with "=" back into a formula cell, so the sheet's XML is what shows it.)
    $sheet = xlsxPart($bytes, 'xl/worksheets/sheet1.xml');
    expect($rows[1][3]->getValue())->toBe('=1+1')
        ->and($sheet)->not->toContain('<f>')
        ->and($sheet)->toMatch('/<c r="D2"[^>]*t="inlineStr"/');

    // Amounts are shown with two decimals and grouped thousands: the built-in format 4 is #,##0.00.
    preg_match('/<c r="B2" s="(\d+)"/', $sheet, $style);
    preg_match_all('/<xf numFmtId="(\d+)"[^>]*xfId="0"/', xlsxPart($bytes, 'xl/styles.xml'), $formats);
    expect($formats[1][(int) ($style[1] ?? -1)] ?? null)->toBe('4');
});

it('writes a header row only for a report with no rows', function (): void {
    ActsInSchool::as(School::factory()->create());
    $report = app(ReportRegistry::class)->get(FixtureReport::KEY);

    expect(sheetCells(app(ExcelWriter::class)->write($report, ['count' => 0])))->toHaveCount(1);
});
