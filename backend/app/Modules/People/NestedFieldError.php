<?php

declare(strict_types=1);

namespace App\Modules\People;

use App\Platform\Http\FieldError;

/**
 * A FieldError from one part of a larger save (the student, a guardian's slot, the enrolment), its field prefixed
 * with the part: `guardians.father.phone`, `enrolment.joined_on`. Field names repeat across the Actions (a phone, a
 * CID), so the caller is told which part refused. The message key is the original error's, a literal checked
 * where that error was thrown.
 */
final class NestedFieldError extends FieldError
{
    private function __construct(string $field, string $messageKey)
    {
        parent::__construct($field, $messageKey);
    }

    public static function in(string $part, FieldError $error): self
    {
        return new self($part.'.'.$error->field, $error->messageKey);
    }
}
