<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/** The side of a posting line: the debit or the credit column. */
enum Side
{
    case Debit;
    case Credit;

    /** The other side, which a reversal posts a line to. */
    public function opposite(): self
    {
        return $this === self::Debit ? self::Credit : self::Debit;
    }
}
