<?php

declare(strict_types=1);

namespace Tests\Support\Money;

use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * The books' party balances less what the money property run's fixture documents put there (MoneyProperty::
 * $fixtureOwed): what Fees' own subledger check is given in the run, since the fixture module (until C16) posts to
 * Fees receivable with no charge behind it. Every other party's balance is the books' own; one at nothing is left
 * out, as PartyBalances does.
 */
final readonly class FixtureLessBalances implements PartyBalances
{
    public function __construct(private PartyBalances $books, private MoneyProperty $run) {}

    public function balance(string $mappingKey, PartyKind $kind, string $partyId, ?CarbonImmutable $asOf = null): Money
    {
        return $this->books->balance($mappingKey, $kind, $partyId, $asOf)->minusAllowingNegative(Money::chhetrum($this->run->fixtureOwed[$partyId] ?? 0));
    }

    public function balances(string $mappingKey, PartyKind $kind, ?CarbonImmutable $asOf = null): array
    {
        $balances = [];
        foreach ($this->books->balances($mappingKey, $kind, $asOf) as $partyId => $balance) {
            $less = $balance->minusAllowingNegative(Money::chhetrum($this->run->fixtureOwed[$partyId] ?? 0));
            if (! $less->isZero()) {
                $balances[$partyId] = $less;
            }
        }

        return $balances;
    }
}
