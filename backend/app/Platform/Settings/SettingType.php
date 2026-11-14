<?php

declare(strict_types=1);

namespace App\Platform\Settings;

use DateTimeImmutable;

/**
 * The type of a registered setting, and so of the JSON value stored for it. `date` is an ISO `Y-m-d` string;
 * `money` is chhetrum as an int, never negative; `list` is a list of strings.
 */
enum SettingType: string
{
    case Int = 'int';
    case Bool = 'bool';
    case String = 'string';
    case Date = 'date';
    case Money = 'money';
    case List = 'list';

    /** Whether $value is a value of this type, exactly (no casting: a form's '3' is not an int). */
    public function accepts(mixed $value): bool
    {
        return match ($this) {
            self::Int => is_int($value),
            self::Bool => is_bool($value),
            self::String => is_string($value),
            self::Date => is_string($value) && self::isDate($value),
            self::Money => is_int($value) && $value >= 0,
            self::List => is_array($value) && array_is_list($value) && array_all($value, fn (mixed $item): bool => is_string($item)),
        };
    }

    private static function isDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }
}
