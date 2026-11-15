<?php

declare(strict_types=1);

namespace App\Platform\Database;

use LogicException;

/**
 * Something that must commit with its caller's own writes ran with no transaction of the caller's open
 * (Transactions::inTransaction): a document number (Numbering::next) or a journal (Poster::post) would commit apart
 * from its document, so a failure after it would leave a gap or an orphan. A programming error, never a user's.
 */
final class NotInTransaction extends LogicException
{
    /** $what names the call, as `Numbering::next() for [fees.receipt]`. */
    public static function make(string $what): self
    {
        return new self("{$what} runs only inside the transaction that saves its document.");
    }
}
