<?php

declare(strict_types=1);

namespace App\Modules\Payables\Ledger;

use App\Modules\Ledger\Contracts\CashCounts;
use App\Modules\Payables\Queries\PettyCashReads;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * Payables' counts of cash (tagged `ledger.cash_counts`; plan E4, G fix wave A): the counts recorded on the petty cash
 * screen (RecordCashCount), of a petty cash float or of cash on hand. The Ledger's close asks them for cash on hand.
 */
final readonly class PayablesCashCounts implements CashCounts
{
    public function __construct(private PettyCashReads $pettyCash) {}

    public function countedOn(string $accountId, CarbonImmutable $day): ?Money
    {
        return $this->pettyCash->countOn($accountId, $day)?->counted_amount;
    }
}
