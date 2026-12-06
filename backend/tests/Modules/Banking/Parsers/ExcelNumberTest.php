<?php

declare(strict_types=1);

use App\Modules\Banking\Parsers\ExcelNumber;

/*
 * A workbook number's stored text as an amount (F2 fix round 2): float noise and scientific notation read as the
 * two-decimal amount they stand for, exactly; a real third decimal refused.
 */

it('reads stored text as the two-decimal amount it stands for, or none', function (string $stored, ?string $amount): void {
    expect(ExcelNumber::twoDecimals($stored))->toBe($amount);
})->with([
    'noise above' => ['1234.5600000000001', '1234.56'],
    'noise below' => ['1234.5599999999999', '1234.56'],
    'scientific' => ['1.23456E3', '1234.56'],
    'large scientific' => ['1.5E+6', '1500000.00'],
    'tiny is nothing' => ['1E-7', '0.00'],
    'negative tiny is nothing' => ['-1E-7', '0.00'],
    'a whole number' => ['150', '150.00'],
    'one decimal' => ['-12.5', '-12.50'],
    'negative noise' => ['-0.30000000000000004', '-0.30'],
    'within a millionth' => ['1234.5600009', '1234.56'],
    'past a millionth' => ['1234.5600011', null],
    'a real third decimal' => ['1234.567', null],
    'half a chhetrum' => ['0.005', null],
    'text' => ['abc', null],
    'empty' => ['', null],
    'a grouped number' => ['1,234.56', null],
]);
