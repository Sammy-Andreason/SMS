<?php

declare(strict_types=1);

namespace App\Platform\Identity;

/**
 * Bhutanese mobile numbers: +975 and 8 digits starting 16, 17 or 77. A number nobody signs in or gets an SMS with (a
 * supplier's) may also be a landline: +975 and 7 digits, its area code 2 to 8 then six digits (`02-322456`).
 */
final class Phone
{
    /** A stored phone, as a POSIX regular expression for database CHECKs (the form normalize() returns). */
    public const string STORED_PATTERN = '^\+975(16|17|77)[0-9]{6}$';

    /** A stored mobile or landline (the form normalizeWithLandline() returns), for database CHECKs. */
    public const string STORED_WITH_LANDLINE_PATTERN = '^\+975((16|17|77)[0-9]{6}|[2-8][0-9]{6})$';

    /**
     * @return string|null `+975XXXXXXXX`, or null when the input is not a valid number. Never throws.
     */
    public static function normalize(string|int|float|null $raw): ?string
    {
        $digits = self::national($raw);

        return $digits !== null && preg_match('/^(?:16|17|77)\d{6}$/', $digits) === 1 ? '+975'.$digits : null;
    }

    /**
     * A mobile as normalize() takes it, or a landline typed with or without its leading 0 (`02-322456`, `2322456`,
     * `+975 2 322456`): `+975` and the digits, or null when it is neither. Never throws. `77` and five digits with no
     * leading 0 is refused as a mobile missing a digit.
     */
    public static function normalizeWithLandline(string|int|float|null $raw): ?string
    {
        $mobile = self::normalize($raw);
        if ($mobile !== null) {
            return $mobile;
        }

        $digits = self::national($raw);

        // 77 and five digits, with no leading 0, is a mobile missing a digit far more often than an area 07 landline
        // starting with 7; that landline is taken with its 0 (07-712345).
        if ($digits === null || preg_match('/^77\d{5}$/', $digits) === 1) {
            return null;
        }

        return preg_match('/^0?([2-8]\d{6})$/', $digits, $match) === 1 ? '+975'.$match[1] : null;
    }

    /** The number without separators, country code or a spreadsheet's ".0": its national digits, or null. */
    private static function national(string|int|float|null $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        if (is_float($raw)) {
            // A spreadsheet cell can hand over 17123456.0.
            if (! is_finite($raw) || $raw < 0 || floor($raw) !== $raw) {
                return null;
            }

            $raw = sprintf('%.0f', $raw);
        }

        if (is_int($raw)) {
            if ($raw < 0) {
                return null;
            }

            $raw = (string) $raw;
        }

        $digits = trim($raw);

        // A spreadsheet suffix: the whole input is digits then ".0". Dots inside a number are separators.
        if (preg_match('/^\d+\.0+$/', $digits) === 1) {
            $digits = (string) preg_replace('/\.0+$/', '', $digits);
        }

        // A leading + is accepted only for the Bhutan country code.
        if (str_starts_with($digits, '+') && ! str_starts_with((string) preg_replace('/[\s\-.()]/', '', $digits), '+975')) {
            return null;
        }

        $digits = (string) preg_replace('/[\s\-.()]/', '', $digits);

        if (str_starts_with($digits, '+')) {
            $digits = substr($digits, 1);
        }

        foreach (['00975', '975'] as $prefix) {
            if (str_starts_with($digits, $prefix)) {
                $digits = substr($digits, strlen($prefix));
                break;
            }
        }

        return $digits;
    }
}
