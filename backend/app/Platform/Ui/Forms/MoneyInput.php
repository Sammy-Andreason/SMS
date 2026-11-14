<?php

declare(strict_types=1);

namespace App\Platform\Ui\Forms;

use App\Platform\Http\FieldError;
use App\Platform\Money\InvalidAmount;
use App\Platform\Money\Money;

/**
 * The money field's value: ngultrum as the person typed it, held by the component as a string, read with
 * Money::parse. Text it cannot read becomes a FieldError on $field, so the kit shows it under the field.
 */
final class MoneyInput
{
    public static function toMoney(?string $typed, string $field): Money
    {
        if ($typed === null || trim($typed) === '') {
            throw new FieldError($field, 'ui.money.required');
        }

        try {
            return Money::parse($typed);
        } catch (InvalidAmount) {
            throw new FieldError($field, 'ui.money.invalid');
        }
    }
}
