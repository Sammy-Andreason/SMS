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
    private function __construct(string $field, string $messageKey)
    {
        parent::__construct($field, $messageKey);
    }

    public static function from(FieldError $error): self
    {
        return new self('admin_'.$error->field, $error->messageKey);
    }
}
