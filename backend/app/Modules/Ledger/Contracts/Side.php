<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/**
 * The side of a posting line: the debit or the credit column. Backed (F3a), so a table outside the ledger can keep a
 * side in a column (`bank_matches.side`, enum_check) and the money line guard can compare it (MoneyLineGuard).
 */
enum Side: string
{
    case Debit = 'debit';
    case Credit = 'credit';
}
