<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/** The side of a posting line: the debit or the credit column. */
enum Side
{
    case Debit;
    case Credit;
}
