<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A party's balance on a control account, from the posted lines (nothing stored): what a student owes on Fees
 * receivable, or what the school holds for them on Fees received in advance.
 */
interface PartyBalances
{
    /**
     * The balance of $partyId on the account $mappingKey points at, from the journals dated $asOf or before (all,
     * when null). Debit-positive on an asset account and credit-positive on any other, so both read as an amount
     * owed or held; it can be negative. A mapping the school has not set up is a programming error (LogicException): a read refuses nobody.
     */
    public function balance(string $mappingKey, PartyKind $kind, string $partyId, ?CarbonImmutable $asOf = null): Money;

    /**
     * Every party of $kind with a balance on the account $mappingKey points at, as balance() reads it, in one read:
     * party id => balance, the parties at nothing left out. A module's subledger check ties to it in both
     * directions (design 10.2, property 2): a party it does not know of with a balance is caught too.
     *
     * @return array<string, Money>
     */
    public function balances(string $mappingKey, PartyKind $kind, ?CarbonImmutable $asOf = null): array;
}
