<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Approvals;

use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Ledger\Queries\JournalApprovals;
use App\Platform\Approvals\Contracts\ApprovalQueue;

/** The manual journals waiting for the signed-in user's decision, in the approvals inbox (plan M5, E5). */
final class JournalsQueue implements ApprovalQueue
{
    public const array MODELS = [JournalDraft::class];

    public function key(): string
    {
        return 'ledger.journals';
    }

    public function label(): string
    {
        return (string) __('approvals.queue.ledger.journals');
    }

    public function permission(): string
    {
        return LedgerPermission::CONTROL_OVERRIDE;
    }

    /** What the journal approvals page lists (JournalApprovals::waiting: never one this user made). */
    public function count(): int
    {
        return JournalApprovals::waiting()->count();
    }

    public function url(): string
    {
        return 'ledger.approvals.journals';
    }
}
