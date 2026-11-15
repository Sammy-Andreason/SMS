<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;

/** An account's name as typed: trimmed; blank or too long is refused (`name`, `ledger.account.name_required`). */
final class AccountName
{
    public static function parse(string $name): string
    {
        $required = new FieldError('name', 'ledger.account.name_required');

        return FieldInput::text($name, $required) ?? throw $required;
    }
}
