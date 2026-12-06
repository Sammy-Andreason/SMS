<?php

declare(strict_types=1);

namespace App\Modules\Banking\Parsers;

/**
 * A workbook number cell's stored text as an amount (F2 fix round 2): Excel stores computed values with float noise
 * (`1234.5600000000001`, `1234.5599999999999`) or in scientific notation (`1.23456E3`). The text is read as an exact
 * decimal, never a float (the exponent expanded by moving the point, compared with bcmath), and taken as the amount
 * with two decimals it is within 0.000001 of; a real third decimal (`1234.567`) is no amount.
 */
final class ExcelNumber
{
    /** How far the stored text may be from a two-decimal amount and still be read as it. */
    private const string TOLERANCE = '0.000001';

    /** The two-decimal amount $stored stands for (`-12.50`, `0.00`), or null when it is no such amount. */
    public static function twoDecimals(string $stored): ?string
    {
        $exact = self::exact(trim($stored));
        if ($exact === null) {
            return null;
        }
        // Rounded half away from zero to two places, then compared with the exact value.
        $rounded = bcadd($exact, str_starts_with($exact, '-') ? '-0.005' : '0.005', 2);
        $off = bcsub($exact, $rounded, 30);
        if (bccomp(ltrim($off, '-'), self::TOLERANCE, 30) > 0) {
            return null;
        }

        return bccomp($rounded, '0', 2) === 0 ? '0.00' : $rounded;
    }

    /**
     * $text as a plain decimal string, the exponent expanded exactly; null when it is not a number.
     *
     * @return numeric-string|null
     */
    private static function exact(string $text): ?string
    {
        if (preg_match('/^(?<sign>[+-]?)(?<whole>\d+)(?:\.(?<fraction>\d+))?(?:[eE](?<exp>[+-]?\d{1,3}))?$/D', $text, $m) !== 1) {
            return null;
        }
        $digits = $m['whole'].($m['fraction'] ?? '');
        $point = strlen($m['whole']) + (int) ($m['exp'] ?? 0);
        if ($point <= 0) {
            $digits = str_repeat('0', 1 - $point).$digits;
            $point = 1;
        } elseif ($point > strlen($digits)) {
            $digits .= str_repeat('0', $point - strlen($digits));
        }
        $whole = ltrim(substr($digits, 0, $point), '0');
        $number = ($m['sign'] === '-' ? '-' : '').($whole === '' ? '0' : $whole).'.'.(substr($digits, $point) ?: '0');

        return is_numeric($number) ? $number : null;
    }
}
