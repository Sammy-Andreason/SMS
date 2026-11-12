<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use RuntimeException;

/**
 * The school may only change between transactions: a session-level setting made
 * inside a transaction is undone if that transaction rolls back.
 */
final class SchoolSwitchInTransaction extends RuntimeException
{
    public static function make(string $action): self
    {
        return new self("Cannot {$action} the current school inside an open database transaction.");
    }
}
