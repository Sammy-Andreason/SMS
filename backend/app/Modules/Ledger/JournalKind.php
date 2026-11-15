<?php

declare(strict_types=1);

namespace App\Modules\Ledger;

/**
 * What a posted journal is (ARCHITECTURE 4.1): a module's posting (normal), a manual journal, an opening balance, or
 * the mirror of another journal (reversal, which names the journal it reverses).
 */
enum JournalKind: string
{
    case Normal = 'normal';
    case Manual = 'manual';
    case Opening = 'opening';
    case Reversal = 'reversal';
}
