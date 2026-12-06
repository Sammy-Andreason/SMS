<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Approvals;

use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Ledger\Queries\JournalApprovals;
use App\Platform\Approvals\ModuleQueue;

/**
 * The manual journals waiting for the signed-in user's decision, in the approvals inbox (plan M5, E5): what the journal
 * approvals page lists (JournalApprovals::waiting, never one they made).
 */
final class JournalsQueue extends ModuleQueue
{
    public const array MODELS = [JournalDraft::class];

    protected const string KEY = 'ledger.journals';

    protected const string PERMISSION = LedgerPermission::CONTROL_OVERRIDE;

    protected const string ROUTE = 'ledger.approvals.journals';

    public function count(): int
    {
        return JournalApprovals::waiting()->count();
    }
}
