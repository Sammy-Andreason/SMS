<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Actions\Concerns\HandlesJournalDrafts;
use App\Modules\Ledger\Models\JournalDraft;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Database\Transactions;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Approves a submitted manual journal draft (design 6.3; D42): by a holder of ledger.control.override who is neither its
 * author, its last editor nor its submitter, even one holding both roles (D34, ApprovalGuard, review m2, re-review I1). For a control line this
 * approval is the override (ruling R1). Refused unless it still waits
 * (`decision|ledger.manual.not_submitted`). Nothing posts: the accountant posts it (PostManualJournal). Auditable
 * writes `ledger.journal_draft.approved`. Locks: the draft FOR UPDATE.
 */
final readonly class ApproveJournalDraft
{
    use HandlesJournalDrafts;

    public function __construct(private CurrentSchool $current, private ApprovalGuard $guard) {}

    public function handle(JournalDraft $draft): JournalDraft
    {
        $this->current->require();

        return Transactions::run(function () use ($draft): JournalDraft {
            return self::decide($this->guard, $draft, ApprovalDecision::Approved);
        });
    }
}
