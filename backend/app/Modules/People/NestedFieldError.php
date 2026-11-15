<?php

declare(strict_types=1);

namespace App\Modules\People;

use App\Platform\Http\FieldError;
use Closure;

/**
 * A FieldError from one part of a larger save (the student, a guardian's slot, the enrolment), its field prefixed
 * with the part: `guardians.father.phone`, `enrolment.joined_on`. Field names repeat across the Actions (a phone, a
 * CID), so the caller is told which part refused. The message key is the original error's, a literal checked
 * where that error was thrown.
 */
final class NestedFieldError extends FieldError
{
    /** @param  array<string, string>  $replace */
    private function __construct(string $field, string $messageKey, array $replace)
    {
        parent::__construct($field, $messageKey, $replace);
    }

    /** The error under its part's prefix, its message and placeholders kept. */
    public static function in(string $part, FieldError $error): self
    {
        return new self($part.'.'.$error->field, $error->messageKey, $error->replace);
    }

    /**
     * Runs one part's save; its FieldError comes back with the part's prefix. An error already nested (by an inner
     * part) and the O8 question (GuardianReuseToConfirm, which names its own field) pass through as they are.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $run
     * @return TResult
     */
    public static function within(string $part, Closure $run): mixed
    {
        try {
            return $run();
        } catch (GuardianReuseToConfirm|NestedFieldError $e) {
            throw $e;
        } catch (FieldError $e) {
            throw self::in($part, $e);
        }
    }
}
