<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\JournalDraftStatus;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Ledger\Models\JournalDraftLine;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Copies a rejected manual journal draft to a new draft (plan M8: a rejected draft is final; it is corrected by a
 * copy, which the principal then sees as a new request): its date, description, override reason and lines, its
 * author the signed-in user. Its lines are still whose they were: the copy's editors start as the rejected draft's
 * makers and the copier, so none of them decides the copy either (fix round 4). Only a rejected draft is copied
 * (`form|ledger.manual.copy_rejected_only`), read again here (it is final, so it needs no lock).
 * ledger.journal.post.
 */
final readonly class CopyJournalDraft
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(JournalDraft $rejected): JournalDraft
    {
        $userId = AccessContext::require(LedgerPermission::JOURNAL_POST)->userId;
        $this->current->require();

        return Transactions::run(function () use ($rejected, $userId): JournalDraft {
            $rejected = JournalDraft::query()->findOrFail($rejected->id);
            if ($rejected->status !== JournalDraftStatus::Rejected) {
                throw new FieldError('form', 'ledger.manual.copy_rejected_only');
            }

            $copy = new JournalDraft([
                'entry_date' => $rejected->entry_date->toDateString(),
                'description' => $rejected->description,
                'override_reason' => $rejected->override_reason,
                'total_amount' => $rejected->total_amount,
                'status' => JournalDraftStatus::Draft,
            ]);
            $copy->forceFill(['created_by_user_id' => $userId, 'updated_by_user_id' => $userId, 'editor_user_ids' => array_values(array_unique([...$rejected->makers(), $userId]))])->save();

            return SaveJournalDraft::writeLines($copy, array_values($rejected->lines()->get()->map(fn (JournalDraftLine $line): array => [
                'account_id' => $line->account_id,
                'debit_amount' => $line->debit_amount,
                'credit_amount' => $line->credit_amount,
                'party_kind' => $line->party_kind,
                'party_id' => $line->party_id,
                'memo' => $line->memo,
            ])->all()));
        });
    }
}
