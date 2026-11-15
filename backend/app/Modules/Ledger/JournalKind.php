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

    /**
     * Whether a journal of this kind may carry a line on 3100 Accumulated surplus (N11): an allow-list, so a kind
     * added later (a manual journal is one already) is refused until it is named here. An opening journal carries
     * the old books' surplus; a reversal may take it back only when it reverses an opening ($reverses).
     */
    public function mayPostSurplus(?self $reverses = null): bool
    {
        return $this === self::Opening || ($this === self::Reversal && $reverses === self::Opening);
    }
}
