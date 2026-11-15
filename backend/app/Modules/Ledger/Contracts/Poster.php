<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

use Carbon\CarbonImmutable;

/**
 * The only way money reaches the books (ARCHITECTURE 4.3). Called by an Action inside its own transaction, so the
 * document and its journal commit together or not at all; never from Http, Livewire or a listener, and never
 * queued (architecture test).
 */
interface Poster
{
    /**
     * Posts one journal for the request, or returns the one already posted for its source key when the payload is
     * the same. Throws Platform\Database\NotInTransaction outside a transaction, and PostingRefused for a request the
     * books refuse: one-sided (`ledger.posting_one_sided`), a mapping not set up (`ledger.mapping_missing`), a date
     * with no open month (`entry_date`, `ledger.period_closed`), the source posted with other content
     * (`ledger.source_conflict`), or a line on accumulated surplus outside an opening (`ledger.surplus_opening_only`).
     */
    public function post(PostingRequest $request): JournalRef;

    /**
     * Posts the mirror of $journal (sides swapped; the same accounts, amounts and parties), keyed by the original's
     * source and $sourceEvent (`voided`), on $entryDate, or when null on the original's date if its month is open and
     * the school's today otherwise (design 3.14). Called again with the same $sourceEvent, it returns the reversal
     * already posted. A journal is reversed once (`ledger.already_reversed`), and a reversal is never reversed
     * (`ledger.reversal_not_reversible`): a correction is a new posting under a new source event (ARCHITECTURE 4.3).
     * A blank $reason is refused (`reason`, `ledger.reversal.reason_required`).
     */
    public function reverse(JournalRef $journal, ?CarbonImmutable $entryDate, string $reason, string $sourceEvent): JournalRef;
}
