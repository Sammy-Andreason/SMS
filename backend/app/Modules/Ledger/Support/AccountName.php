<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;

/** An account's name as typed: trimmed; blank or too long is refused (`$field`, `ledger.account.name_required`). */
final class AccountName
{
    public static function parse(string $name, string $field = 'name'): string
    {
        $required = new FieldError($field, 'ledger.account.name_required');

        return FieldInput::text($name, $required) ?? throw $required;
    }
}
