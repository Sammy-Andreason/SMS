<?php

declare(strict_types=1);

namespace App\Platform\Owner;

use App\Platform\Http\FieldError;

/**
 * A FieldError of the new school's first admin (FirstAdminCreator), its field renamed to the owner form's own:
 * `email` is `admin_email`, beside the school's own `name`. The message key is the original error's, a literal
 * checked where that error was thrown.
 */
final class FirstAdminFieldError extends FieldError
{
    /** @param  array<string, string>  $replace */
    private function __construct(string $field, string $messageKey, array $replace)
    {
        parent::__construct($field, $messageKey, $replace);
    }

    /** The error under the owner form's field, its message and placeholders kept. */
    public static function from(FieldError $error): self
    {
        return new self('admin_'.$error->field, $error->messageKey, $error->replace);
    }
}
