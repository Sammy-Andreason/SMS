<?php

declare(strict_types=1);

namespace App\Modules\Ledger;

/**
 * Where a manual journal draft stands (design 3.11, 6.3; D42; plan M8): `draft` (the accountant's work in progress,
 * its lines rewritten freely), then `posted` (its journal written; P18). With the school's approval switched on
 * (`ledger.manual_journal.needs_approval`) a draft is `submitted` first, then `approved` or `rejected` by the
 * principal (never its maker); only an approved one posts. Rejected and posted are final (the freeze trigger); a
 * rejected draft is corrected by a copy, a new draft.
 */
enum JournalDraftStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Posted = 'posted';
}
