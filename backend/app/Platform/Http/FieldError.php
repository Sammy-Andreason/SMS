<?php

declare(strict_types=1);

namespace App\Platform\Http;

use DomainException;

/**
 * An Action's field-level rule failed (last school admin, guardian contact mismatch). The API renders it as
 * 422 validation.failed with errors[$field]; the web kit shows it under the field. $messageKey is a
 * translation key; the message never names anything outside the current school.
 */
class FieldError extends DomainException
{
    /**
     * @param  array<string, string>  $replace  the message's placeholders (`:name`), from the current school only
     */
    public function __construct(public readonly string $field, public readonly string $messageKey, public readonly array $replace = [])
    {
        parent::__construct($messageKey);
    }

    /** The translated message, its placeholders filled. */
    public function message(): string
    {
        return (string) __($this->messageKey, $this->replace);
    }
}
