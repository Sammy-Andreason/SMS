<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries;

use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\JournalDraft;
use App\Platform\Authorization\AccessContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * The manual journals waiting for the signed-in user's decision (design 6.3; D42; plan L3, E5): submitted and never one
 * they made (JournalDraft::awaitingDecisionBy, the one rule), and none at all without ledger.control.override, which
 * decides every manual journal (a control line's included). The approvals screen lists them; the approvals inbox counts
 * them (Approvals\JournalsQueue).
 */
final class JournalApprovals
{
    /** @return Builder<JournalDraft> */
    public static function waiting(): Builder
    {
        $access = AccessContext::current();
        if ($access === null || ! AccessContext::currentCan(LedgerPermission::CONTROL_OVERRIDE)) {
            return JournalDraft::query()->whereKey([]);
        }

        return JournalDraft::query()->awaitingDecisionBy($access->userId);
    }
}
