<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\AccountUsage;
use App\Modules\Ledger\Models\JournalLine;

/**
 * The ledger's own use of an account: one with posted lines (and so any balance) is never archived (ArchiveAccount,
 * through the `ledger.account_usage` tag). The lines trigger holds the account FOR SHARE and the archive holds it
 * FOR UPDATE before asking, so a posting and an archive never cross (design 5.5, step 9).
 */
final readonly class JournalAccountUsage implements AccountUsage
{
    public function usesAccount(string $accountId): bool
    {
        return JournalLine::query()->where('account_id', $accountId)->exists();
    }
}
