<?php

declare(strict_types=1);

namespace App\Platform\Database;

use Illuminate\Database\QueryException;
use RuntimeException;
use Throwable;

/**
 * What is reported for an error a run catches and goes on from (phase C review M10): what failed and the error's
 * class, a refusal's message key, its SQLSTATE when it has one, a database error's constraint name (re-review R4),
 * and where it was thrown; never its message or the error itself (no `previous`). A QueryException's message holds
 * its bindings, which may be a guardian's phone or a name; the log must not. SmsDeliveryFailed is the same rule for
 * the SMS gateway.
 */
final class ScrubbedFailure extends RuntimeException
{
    /** $what names the work and the ids it was for (no personal data): "Reminder for student [id]". */
    public static function of(string $what, Throwable $error): self
    {
        $code = $error->getCode();
        $state = is_string($code) && $code !== '' ? " (SQLSTATE {$code})" : '';
        // A refusal's message key (FieldError, PostingRefused: a translation key, never data) says what was refused.
        $key = get_object_vars($error)['messageKey'] ?? null;
        $key = is_string($key) ? " [{$key}]" : '';
        // A database error's constraint (re-review R4): SQLSTATE 23505 alone does not say which. Violation reads the
        // name from the driver's first line only, never the DETAIL line that carries the row's values.
        $name = $error instanceof QueryException ? Violation::constraint($error) : null;
        $constraint = $name === null ? '' : " [constraint {$name}]";

        return new self("{$what} failed: ".$error::class."{$key}{$state}{$constraint} at ".basename($error->getFile()).':'.$error->getLine().'.');
    }
}
