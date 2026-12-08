<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Actions\Concerns\HandlesJournalDrafts;
use App\Modules\Ledger\JournalDraftStatus;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\JournalDraft;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Discards a manual journal draft nobody will post (phase L review I2b), with a reason
 * (`reason|ledger.manual.discard_reason_required`): a draft, one waiting for the principal, or an approved one. Anyone
 * who may post (ledger.journal.post) may discard any of them, not only its maker (ruling, Phase G fix wave B: the
 * accountants of one school share the drafts; the reason is kept and shown on the draft's page). Refused for any other (`form|ledger.manual.not_discardable`: rejected, posted or discarded
 * already). A discarded draft is final (the freeze trigger) and never counts as waiting for anything (the approvals
 * list and nav, the month close's open drafts). Its lines stay as they were, and so does any decision. Auditable
 * writes `ledger.journal_draft.discarded` with the reason. ledger.journal.post. Locks: the draft FOR UPDATE.
 */
final readonly class DiscardJournalDraft
{
    use HandlesJournalDrafts;

    public function __construct(private CurrentSchool $current) {}

    public function handle(JournalDraft $draft, ?string $reason): JournalDraft
    {
        AccessContext::require(LedgerPermission::JOURNAL_POST);
        $this->current->require();
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'ledger.manual.discard_reason_required'), FieldInput::MAX_LONG_TEXT);

        return Transactions::run(function () use ($draft, $reason): JournalDraft {
            $locked = self::lockDraft($draft);
            if (! $locked->status->isDiscardable()) {
                throw new FieldError('form', 'ledger.manual.not_discardable');
            }

            $locked->forceFill(['status' => JournalDraftStatus::Discarded])->withAuditReason($reason)->save();
            self::sync($draft, $locked);

            return $locked;
        });
    }
}
