<?php

declare(strict_types=1);

namespace App\Platform\Reporting;

use App\Platform\Money\Money;

/** What both writers ask of a report cell: whether it is a number (Money or a count), written and aligned as one. */
final class ReportValue
{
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
