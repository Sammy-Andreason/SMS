<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/**
 * What a module's posting is (amendment A3): an ordinary document event, or an opening balance a module posts for
 * itself (C15's arrears and credits). Manual journals and reversals stay inside the ledger.
 */
enum PostingKind: string
{
    case Normal = 'normal';
    case Opening = 'opening';
}
