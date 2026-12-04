<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Actions\Concerns\HandlesJournalDrafts;
use App\Modules\Ledger\Models\JournalDraft;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Rejects a submitted manual journal draft with a reason (design 6.3; D42): by a holder of ledger.control.override
 * who is not its maker (D34, ApprovalGuard). Refused unless it still waits (`decision|ledger.manual.not_submitted`).
 * A rejected draft is final (plan M8): it is corrected by a copy (SaveJournalDraft's $copyOf). Auditable writes
 * `ledger.journal_draft.rejected` with the reason. Locks: the draft FOR UPDATE.
 */
final readonly class RejectJournalDraft
{
    use HandlesJournalDrafts;

    public function __construct(private CurrentSchool $current, private ApprovalGuard $guard) {}

    public function handle(JournalDraft $draft, ?string $reason): JournalDraft
    {
        $this->current->require();
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'ledger.manual.decision_reason_required'), FieldInput::MAX_LONG_TEXT);

        return Transactions::run(function () use ($draft, $reason): JournalDraft {
            $decided = self::decide($this->guard, $draft, ApprovalDecision::Rejected, $reason);
            $draft->setRawAttributes($decided->getAttributes(), true);

            return $decided;
        });
    }
}
