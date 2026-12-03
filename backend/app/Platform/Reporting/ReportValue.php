<?php

declare(strict_types=1);

namespace App\Platform\Reporting;

use App\Platform\Money\Money;

/**
 * What the writers and a screen ask of a report cell: whether it is a number (Money or a count), written and aligned as
 * one, and its text as a PDF or a screen prints it.
 */
final class ReportValue
{
    /**
     * The cell as text: Money as `Nu. 14,000.00`, a bool as yes or no, nothing for null.
     *
     * @param  scalar|Money|null  $value
     */
    public static function text(mixed $value): string
    {
        return match (true) {
            $value instanceof Money => $value->format(),
            is_bool($value) => (string) __($value ? 'reports.yes' : 'reports.no'),
            $value === null => '',
            default => (string) $value,
        };
    }

    /**
     * @param  scalar|Money|null  $value
     *
     * @phpstan-assert-if-true Money|int|float $value
     */
    public static function isNumber(mixed $value): bool
    {
        return $value instanceof Money || is_int($value) || is_float($value);
    }
}
