<?php

declare(strict_types=1);

namespace App\Platform\Http;

use App\Platform\Identity\Identifier;
use App\Platform\Identity\Phone;
use BackedEnum;

/**
 * Parsing for the $data values of the modules' Actions. Each method returns the stored form (null for blank) or
 * throws the FieldError it is given; none echoes the value.
 */
final class FieldInput
{
    /** The longest free text stored for a name, a number or a code. */
    public const int MAX_TEXT = 255;

    /** The longest free text stored for a remark, a note or a questionnaire answer. */
    public const int MAX_LONG_TEXT = 2000;

    /** Trimmed, or null when blank. Refused when it is not text or is longer than $max characters. */
    public static function text(mixed $value, FieldError $invalid, int $max = self::MAX_TEXT): ?string
    {
        if ($value !== null && ! is_string($value)) {
            throw $invalid;
        }

        $value = $value === null ? '' : trim($value);

        if (mb_strlen($value) > $max) {
            throw $invalid;
        }

        return $value === '' ? null : $value;
    }

    /** Text that must be given: as text(), and refused with $missing when it is blank, not text or too long. */
    public static function requiredText(mixed $value, FieldError $missing, int $max = self::MAX_TEXT): string
    {
        return self::text($value, $missing, $max) ?? throw $missing;
    }

    /** Lowercase and trimmed (Identifier::normalizeEmail), or null when blank. */
    public static function email(mixed $value, FieldError $invalid): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        return (is_string($value) ? Identifier::normalizeEmail($value) : null) ?? throw $invalid;
    }

    /** +975XXXXXXXX (Phone::normalize), or null when blank. */
    public static function phone(mixed $value, FieldError $invalid): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        return (is_string($value) || is_int($value) ? Phone::normalize($value) : null) ?? throw $invalid;
    }

    /** +975 and a mobile's or a landline's digits (Phone::normalizeWithLandline), or null when blank. */
    public static function phoneWithLandline(mixed $value, FieldError $invalid): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        return (is_string($value) || is_int($value) ? Phone::normalizeWithLandline($value) : null) ?? throw $invalid;
    }

    /** A real Y-m-d date, or null when blank. */
    public static function date(mixed $value, FieldError $invalid): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_string($value) && self::isDate($value) ? $value : throw $invalid;
    }

    /** Whether $value is a real date written Y-m-d. */
    public static function isDate(string $value): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** A date that must be given: as date(), and refused with $missing (else $invalid) when it is not. */
    public static function requiredDate(mixed $value, FieldError $invalid, ?FieldError $missing = null): string
    {
        return self::date($value, $invalid) ?? throw $missing ?? $invalid;
    }

    /** true, false, or exactly what a form or JSON sends for them: 1, 0, '1', '0', 'true', 'false'. */
    public static function bool(mixed $value, FieldError $invalid): bool
    {
        return match (true) {
            $value === true, $value === 1, $value === '1', $value === 'true' => true,
            $value === false, $value === 0, $value === '0', $value === 'false' => false,
            default => throw $invalid,
        };
    }

    /**
     * A case of $enum, given as the case or its value.
     *
     * @template TEnum of BackedEnum
     *
     * @param  class-string<TEnum>  $enum
     * @return TEnum
     */
    public static function enum(mixed $value, string $enum, FieldError $invalid): BackedEnum
    {
        if ($value instanceof $enum) {
            return $value;
        }

        return (is_string($value) ? $enum::tryFrom($value) : null) ?? throw $invalid;
    }
}
