<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\JournalDraftStatus;
use App\Modules\Ledger\Models\JournalDraft;
use App\Platform\Settings\Settings;
use App\Platform\Ui\Contracts\NavCondition;

/**
 * When "Journal approvals" shows in the nav (L3 review m6): while the school wants approval of manual journals, or
 * while one waits (a draft with a control line waits whatever the setting).
 */
final readonly class JournalApprovalsShown implements NavCondition
{
    public function __construct(private Settings $settings) {}

    public function shows(): bool
    {
        return $this->settings->bool(JournalDraft::NEEDS_APPROVAL_SETTING)
            || JournalDraft::query()->where('status', JournalDraftStatus::Submitted)->exists();
    }
}
