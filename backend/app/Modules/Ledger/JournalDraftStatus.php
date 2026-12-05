<?php

declare(strict_types=1);

namespace App\Modules\Ledger;

/**
 * Where a manual journal draft stands (design 3.11, 6.3; D42; plan M8): `draft` (the accountant's work in progress,
 * its lines rewritten freely), then `posted` (its journal written; P18). With the school's approval switched on
 * (`ledger.manual_journal.needs_approval`) a draft is `submitted` first, then `approved` or `rejected` by the
 * principal (never its maker); only an approved one posts. A draft with a line on a control account always goes
 * for approval, whatever the setting (L3 ruling R1): the principal's approval is the override. A draft, a submitted or an
 * approved one nobody will post is `discarded` with a reason (DiscardJournalDraft; phase L review I2b), so it never
 * waits for anything again. Rejected, posted and discarded are final (the freeze trigger); a rejected draft is
 * corrected by a copy, a new draft.
 */
enum JournalDraftStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Posted = 'posted';
    case Discarded = 'discarded';

    /** Whether its date, description and lines may still change (SaveJournalDraft), and it may be submitted. */
    public function isEditable(): bool
    {
        return $this === self::Draft;
    }

    /** Whether it may still be discarded: a draft, one waiting for a decision (its maker's withdrawal) or an approved one. */
    public function isDiscardable(): bool
    {
        return in_array($this, [self::Draft, self::Submitted, self::Approved], true);
    }
}
