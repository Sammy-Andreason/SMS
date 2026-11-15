<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Queries\BalanceQueries;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use LogicException;

/**
 * PartyBalances from journal_lines. The mapping's account is read whether archived or not: a control account with
 * lines is never archived (the posted-account trigger), and one without lines has a balance of nothing anyway.
 */
final readonly class LedgerPartyBalances implements PartyBalances
{
    public function balance(string $mappingKey, PartyKind $kind, string $partyId, ?CarbonImmutable $asOf = null): Money
    {
        $account = AccountMapping::query()->with('account')->where('mapping_key', $mappingKey)->first()->account
            ?? throw new LogicException("PartyBalances::balance() asked for the mapping [{$mappingKey}], which the school has not set up.");

        if (! Str::isUuid($partyId)) {
            return Money::zero();
        }

        ['debit' => $debit, 'credit' => $credit] = BalanceQueries::partyTotals($account->id, $kind, $partyId, $asOf);

        return $account->type === AccountType::Asset ? $debit->minusAllowingNegative($credit) : $credit->minusAllowingNegative($debit);
    }
}
