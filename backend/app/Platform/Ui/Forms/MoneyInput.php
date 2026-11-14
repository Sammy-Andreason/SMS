<?php

declare(strict_types=1);

namespace App\Platform\Ui\Forms;

use App\Platform\Http\FieldError;
use App\Platform\Money\InvalidAmount;
use App\Platform\Money\Money;

/**
 * The money field's value: ngultrum as the person typed it, held by the component as a string, read with
 * Money::parse after trimming the whitespace around it (a pasted amount often brings a tab or a line break; a NUL
 * is not whitespace and is refused). Text it cannot read becomes a FieldError on $field, so the kit shows it under
 * the field.
 */
final class MoneyInput
{
    /** Whitespace around a typed amount: trim()'s default list without the NUL byte. */
    private const string WHITESPACE = " \t\n\r\x0B";

    public static function toMoney(?string $typed, string $field): Money
    {
        $typed = trim($typed ?? '', self::WHITESPACE);

        if ($typed === '') {
            throw new FieldError($field, 'ui.money.required');
        }

        try {
            return Money::parse($typed);
        } catch (InvalidAmount) {
            throw new FieldError($field, 'ui.money.invalid');
        }
    }
}
