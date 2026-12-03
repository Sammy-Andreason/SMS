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
     * before the switch-over date (`entry_date`, `ledger.before_switch_over`) or any date while Books setup is not
     * complete (`ledger.books.not_set_up`), a date with no open month (`entry_date`, `ledger.period_closed`), the
     * source posted with other content (`ledger.source_conflict`), a line on accumulated surplus outside an opening
     * (`ledger.surplus_opening_only`), or a race for the same source lost to another caller (`ledger.posted_meanwhile`).
     *
     * A replay returns the journal only while the request would still be posted: the refusals come first, so once
     * its month is closed the same request is refused (a posted account is never archived, so its mapping stays live). A caller's own idempotency (by its
     * document's id or status, design 5.3) comes before it posts. A source reversed is posted again only under a new
     * source event (`recorded#2`): its first key is used for good.
     */
    public function post(PostingRequest $request): JournalRef;

    /**
     * Posts the mirror of $journal (sides swapped; the same accounts, amounts and parties), keyed by the original's
     * source and $sourceEvent (`voided`), on $entryDate, or when null on the original's date if its month is open and
     * the school's today otherwise (design 3.14). Called again with the same $sourceEvent, it returns the reversal
     * already posted. A journal is reversed once (`ledger.already_reversed`), and a reversal is never reversed
     * (`ledger.reversal_not_reversible`): a correction is a new posting under a new source event (ARCHITECTURE 4.3).
     * A blank $reason is refused (`reason`, `ledger.reversal.reason_required`), and so is a date before the
     * original's (`entry_date`, `ledger.reversal.before_original`). Unlike post(), the replay returns the
     * reversal whatever the month's state now; a race to reverse lost to another caller is `ledger.posted_meanwhile`.
     * A caller reversing several journals (a payment and its later advance journals, C9) reverses them in entry date
     * order, so it takes the journal counters of the years in one order.
     */
    public function reverse(JournalRef $journal, ?CarbonImmutable $entryDate, string $reason, string $sourceEvent): JournalRef;

    /**
     * The journal posted for the source key ($sourceType, $sourceId, $sourceEvent), or null when there is none: how a
     * module finds the journal it reverses (a payment voided after its month closed, C9), since its own facts keep
     * no journal id. A plain read, with no lock and no transaction needed; it refuses nothing.
     */
    public function posted(string $sourceType, string $sourceId, string $sourceEvent): ?JournalRef;

    /**
     * posted() for many sources of one type and event at once (a payment's later journals, C9): the journal of each
     * of $sourceIds that has one, by source id; those with none are left out. One plain read.
     *
     * @param  list<string>  $sourceIds
     * @return array<string, JournalRef>
     */
    public function postedMany(string $sourceType, array $sourceIds, string $sourceEvent): array;
}
