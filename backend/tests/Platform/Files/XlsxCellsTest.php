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

/**
 * A workbook of the given first sheet XML (inside <sheetData>), its workbook and relationships as $workbook and $rels
 * give them (the plain ones by default), its parts deflated. As a hostile file may be laid out.
 */
function xcBook(string $sheetData, ?string $workbook = null, ?string $rels = null, string $before = ''): string
{
    $path = tempnam(sys_get_temp_dir(), 'xc-').'.xlsx';
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
    $zip->addFromString('xl/workbook.xml', $workbook ?? '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="S" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', $rels ?? '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0"?>'.$before.'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$sheetData.'</sheetData></worksheet>');
    foreach (['xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/worksheets/sheet1.xml'] as $name) {
        $zip->setCompressionName($name, ZipArchive::CM_DEFLATE, 9);
    }
    $zip->close();

    return $path;
}

it('refuses a formula whose saved result is empty, but keeps a text formula\'s empty result (F2 fix round 2, I-A)', function (string $cell, string $expected): void {
    $path = xcBook('<row r="1"><c r="A1"><v>5</v></c>'.$cell.'</row>');

    expect(xcUnsaved($path))->toBe($expected);
    @unlink($path);
})->with([
    'an empty <v></v>' => ['<c r="B1"><f>A1*2</f><v></v></c>', 'B1'],
    'an empty <v/>' => ['<c r="B1"><f>A1*2</f><v/></c>', 'B1'],
    'blank <v> </v>' => ['<c r="B1"><f>A1*2</f><v> </v></c>', 'B1'],
    'a text formula with an empty result' => ['<c r="B1" t="str"><f>""</f><v></v></c>', ''],
    'a saved result' => ['<c r="B1"><f>A1*2</f><v>10</v></c>', ''],
]);

it('refuses a number cell whose stored text is too long, in little memory (F2 fix round 2, I-B)', function (): void {
    $digits = str_repeat('1', 2_000_000);
    $rows = '';
    for ($i = 1; $i <= 30; $i++) {
        $rows .= '<row r="'.$i.'"><c r="A'.$i.'"><v>'.$digits.'</v></c></row>';
    }
    $path = xcBook($rows);
    unset($rows, $digits);

    memory_reset_peak_usage();
    $before = memory_get_usage();
    expect(xcUnsaved($path))->toBe(SheetRefused::NUMBER_TOO_LONG)
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(8 * 1024 * 1024)
        ->and(filesize($path))->toBeLessThan(1024 * 1024);
    @unlink($path);
});

it('refuses, before reading it, a sheet or another part larger unzipped than the limits (F2 fix round 2, I-B)', function (): void {
    config(['files.sheet_xml_max_bytes' => 4096, 'files.sheet_part_max_bytes' => 2048]);
    $big = xcBook(str_repeat('<row><c><v>1</v></c></row>', 400));
    $shared = xcWorkbook([['Name'], ['Fee deposit']]);
    $zip = new ZipArchive;
    $zip->open($shared);
    $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.str_repeat('<si><t>x</t></si>', 400).'</sst>');
    $zip->close();

    expect(xcUnsaved($big))->toBe(SheetRefused::TOO_LARGE)
        ->and(xcUnsaved($shared))->toBe(SheetRefused::TOO_LARGE);
    config(['files.sheet_xml_max_bytes' => 64 * 1024 * 1024, 'files.sheet_part_max_bytes' => 32 * 1024 * 1024]);
    expect(xcUnsaved(xcWorkbook([['Name'], ['Fee deposit']])))->toBe('');
    @unlink($big);
    @unlink($shared);
});

it('refuses a sheet that declares a DOCTYPE (F2 fix round 2)', function (): void {
    $path = xcBook('<row r="1"><c r="A1"><v>5</v></c></row>', before: '<!DOCTYPE worksheet [<!ENTITY x "1">]>');

    expect(xcUnsaved($path))->toBe(SheetRefused::UNREADABLE);
    @unlink($path);
});

it('refuses a workbook whose first sheet the library could find elsewhere (re-review m1)', function (string $what): void {
    $ns = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
    $rel = fn (string $id, string $target): string => '<Relationship Id="'.$id.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="'.$target.'"/>';
    $rels = fn (string $inside): string => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$inside.'</Relationships>';
    $path = match ($what) {
        'the id under another prefix' => xcBook('<row r="1"><c r="A1"><v>5</v></c></row>', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:q="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="S" sheetId="1" q:id="rId1"/></sheets></workbook>'),
        'two relationships with the id' => xcBook('<row r="1"><c r="A1"><v>5</v></c></row>', null, $rels($rel('rId1', 'worksheets/sheet1.xml').$rel('rId1', '/xl/worksheets/sheet1.xml'))),
        default => xcBook('<row r="1"><c r="A1"><v>5</v></c></row>', null, $rels($rel('rId1', '/worksheets/sheet1.xml'))),
    };

    expect(xcUnsaved($path))->toBe(SheetRefused::UNREADABLE);
    @unlink($path);
})->with(['the id under another prefix', 'two relationships with the id', 'a target outside xl']);

it('reads the plain layouts the library reads: a target under /xl/ and a relative one', function (): void {
    $rels = '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="/xl/worksheets/sheet1.xml"/></Relationships>';
    $absolute = xcBook('<row r="1"><c r="A1"><v>5</v></c></row>', null, $rels);
    $relative = xcBook('<row r="1"><c r="A1"><v>5</v></c></row>');

    expect(XlsxCells::scan($absolute)->number('A1'))->toBe('5')
        ->and(XlsxCells::scan($relative)->number('A1'))->toBe('5');
    @unlink($absolute);
    @unlink($relative);
});

it('reads a prefixed sheet element as the library does, by its literal r:id (F2 fix round 3, m2)', function (): void {
    $ns = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
    $path = xcBook('<row r="1"><c r="A1"><v>5</v></c></row>', '<?xml version="1.0"?><workbook '.$ns.'><sheets><x:sheet xmlns:x="http://schemas.openxmlformats.org/spreadsheetml/2006/main" name="S" sheetId="1" r:id="rId1"/></sheets></workbook>');

    expect(XlsxCells::scan($path)->number('A1'))->toBe('5');
    @unlink($path);
});

it('keeps a text formula\'s long result, and refuses only a number cell over the cap, naming it (F2 fix round 3, I-C)', function (): void {
    $text = xcBook('<row r="1"><c r="A1" t="str"><f>REPT("a",200)</f><v>'.str_repeat('a', 200).'</v></c><c r="B1" t="inlineStr"><is><t>'.str_repeat('b', 300).'</t></is></c></row>');
    $number = xcBook('<row r="1"><c r="A1"><v>5</v></c><c r="B1"><v>'.str_repeat('1', 65).'</v></c></row>');

    expect(xcUnsaved($text))->toBe('')
        ->and(XlsxCells::scan($text)->formulas)->toBeTrue();
    try {
        XlsxCells::scan($number);
        $refused = null;
    } catch (SheetRefused $e) {
        $refused = [$e->reason, $e->cell];
    }
    expect($refused)->toBe([SheetRefused::NUMBER_TOO_LONG, 'B1']);
    @unlink($text);
    @unlink($number);
});

it('counts what each part really inflates to, not what the zip says, and refuses in words past the limit (F2 fix round 3, I-D)', function (): void {
    config(['files.sheet_part_max_bytes' => 1024 * 1024]);
    // Shared strings that inflate to 3 MB, stated as 1,000 bytes in both zip headers.
    $path = xcBook('<row r="1"><c r="A1" t="s"><v>0</v></c></row>');
    $zip = new ZipArchive;
    $zip->open($path);
    $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="1" uniqueCount="1"><si><t>'.str_repeat('a', 3 * 1024 * 1024).'</t></si></sst>');
    $zip->setCompressionName('xl/sharedStrings.xml', ZipArchive::CM_DEFLATE, 9);
    $zip->close();
    xcStateSize($path, 'xl/sharedStrings.xml', 1000);
    $zip->open($path);
    expect($zip->statName('xl/sharedStrings.xml')['size'] ?? null)->toBe(1000);
    $zip->close();

    memory_reset_peak_usage();
    $before = memory_get_usage();
    expect(xcUnsaved($path))->toBe(SheetRefused::TOO_LARGE)
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(8 * 1024 * 1024);
    config(['files.sheet_part_max_bytes' => 32 * 1024 * 1024]);
    @unlink($path);
});

it('refuses a DOCTYPE in any part of the workbook the library reads (F2 fix round 3, m6)', function (string $part): void {
    $path = xcBook('<row r="1"><c r="A1"><v>5</v></c></row>');
    $zip = new ZipArchive;
    $zip->open($path);
    $zip->addFromString($part, '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a "aaaa">]><x xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"/>');
    $zip->close();

    expect(xcUnsaved($path))->toBe(SheetRefused::UNREADABLE);
    @unlink($path);
})->with(['xl/sharedStrings.xml', 'xl/styles.xml']);

/** Rewrites the uncompressed size the zip states for $name, in its local header and its central directory entry. */
function xcStateSize(string $path, string $name, int $size): void
{
    $bytes = (string) file_get_contents($path);
    foreach (["PK\x03\x04" => [26, 30, 22], "PK\x01\x02" => [28, 46, 24]] as $signature => [$lengthAt, $nameAt, $sizeAt]) {
        $at = 0;
        while (($found = strpos($bytes, $signature, $at)) !== false) {
            $length = unpack('v', substr($bytes, $found + $lengthAt, 2));
            $length = is_array($length) && is_int($length[1] ?? null) ? $length[1] : 0;
            if (substr($bytes, $found + $nameAt, $length) === $name) {
                $bytes = substr_replace($bytes, pack('V', $size), $found + $sizeAt, 4);
            }
            $at = $found + 4;
        }
    }
    file_put_contents($path, $bytes);
}
