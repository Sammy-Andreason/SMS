<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * Where a module keeps the counts of cash (plan G fix wave A; Phase G review M-4): asked by the close's "cash on hand
 * is counted" check (LedgerCloseChecks), which compares the count of a cash on hand account at a month's last day with
 * the account's balance in the books. Implementations are tagged `ledger.cash_counts` (TAG) in their module's provider
 * and asked while their module is on or was switched off after use (TaggedOnModules; Payables, from the counts on its
 * petty cash screen).
 */
interface CashCounts
{
    public const string TAG = 'ledger.cash_counts';

    /** The amount counted in the money account $accountId on $day (the latest count entered that day stands), or null. */
    public function countedOn(string $accountId, CarbonImmutable $day): ?Money;
}
