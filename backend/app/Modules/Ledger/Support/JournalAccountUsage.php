<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\AccountUsage;
use App\Modules\Ledger\Queries\AccountLines;

/**
 * The ledger's own use of an account: one with posted lines (and so any balance) is never archived (ArchiveAccount,
 * through the `ledger.account_usage` tag). A posting holds the account FOR SHARE (journal_lines_account) and the
 * archive holds it FOR UPDATE before asking, so a line written while the archive runs is seen, or waits for it.
 */
final readonly class JournalAccountUsage implements AccountUsage
{
    public function usesAccount(string $accountId): bool
    {
        return AccountLines::exist($accountId);
    }
}
