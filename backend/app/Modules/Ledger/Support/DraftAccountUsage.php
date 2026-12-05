<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\AccountUsage;
use App\Modules\Ledger\JournalDraftStatus;
use App\Modules\Ledger\Models\JournalDraftLine;
use Illuminate\Database\Eloquent\Builder;

/**
 * The ledger's manual journals waiting to post (phase L review I2c): an account named by a line of a draft submitted
 * for the principal or approved by them is in use, so it is neither archived nor retyped under the approval
 * (ArchiveAccount, SaveAccount, through the `ledger.account_usage` tag). A plain draft holds nothing (it is work in
 * progress, and is refused when it posts), and neither does a rejected, posted or discarded one.
 */
final readonly class DraftAccountUsage implements AccountUsage
{
    public function usesAccount(string $accountId): bool
    {
        return JournalDraftLine::query()->where('account_id', $accountId)
            ->whereHas('draft', fn (Builder $draft) => $draft->whereIn('status', [JournalDraftStatus::Submitted, JournalDraftStatus::Approved]))
            ->exists();
    }
}
