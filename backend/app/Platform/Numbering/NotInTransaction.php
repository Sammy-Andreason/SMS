<?php

declare(strict_types=1);

namespace App\Platform\Numbering;

use LogicException;

/**
 * A number was asked for with no transaction of the caller's own open. Its document would commit apart from the
 * number, so a failure after it would leave a gap: a programming error, never a user's.
 */
final class NotInTransaction extends LogicException
{
    public static function make(string $counterKey): self
    {
        return new self("Numbering::next() for [{$counterKey}] runs only inside the transaction that saves its document.");
    }
}
