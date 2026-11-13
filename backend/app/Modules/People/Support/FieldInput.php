<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

use App\Platform\Http\FieldError;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\Phone;
use BackedEnum;

/**
 * Parsing for the People Actions' $data values. Each method returns the stored form (null for blank) or throws the
 * FieldError it is given; none echoes the value.
 */
final class FieldInput
{
    /** Trimmed, or null when blank. */
    public static function text(mixed $value, FieldError $invalid): ?string
    {
        if ($value !== null && ! is_string($value)) {
            throw $invalid;
        }

        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : $value;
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

    /** A real Y-m-d date, or null when blank. */
    public static function date(mixed $value, FieldError $invalid): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return $value;
        }

        throw $invalid;
    }

    public static function bool(mixed $value, FieldError $invalid): bool
    {
        return is_bool($value) ? $value : (filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? throw $invalid);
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
