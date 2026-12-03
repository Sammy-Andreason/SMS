<?php

declare(strict_types=1);

namespace Tests\Support\Money;

use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * The books' party balances less what the money property run's fixture documents put on Fees receivable
 * (MoneyProperty::$fixtureOwed): what Fees' own subledger checks are given in the run, since the fixture module
 * (until C16) posts to Fees receivable with no charge behind it. Every other balance (another party's, or on another
 * account, such as Fees received in advance) is the books' own; one at nothing is left out, as PartyBalances does.
 */
final readonly class FixtureLessBalances implements PartyBalances
{
    public function __construct(private PartyBalances $books, private MoneyProperty $run) {}

    public function balance(string $mappingKey, PartyKind $kind, string $partyId, ?CarbonImmutable $asOf = null): Money
    {
        return $this->books->balance($mappingKey, $kind, $partyId, $asOf)->minusAllowingNegative($this->fixture($mappingKey, $partyId));
    }

    public function balances(string $mappingKey, PartyKind $kind, ?CarbonImmutable $asOf = null): array
    {
        $balances = [];
        foreach ($this->books->balances($mappingKey, $kind, $asOf) as $partyId => $balance) {
            $less = $balance->minusAllowingNegative($this->fixture($mappingKey, $partyId));
            if (! $less->isZero()) {
                $balances[$partyId] = $less;
            }
        }

        return $balances;
    }

    /** What the fixture's documents put on $mappingKey for $partyId: only ever on Fees receivable. */
    private function fixture(string $mappingKey, string $partyId): Money
    {
        return Money::chhetrum($mappingKey === ChargeIssued::RECEIVABLE ? $this->run->fixtureOwed[$partyId] ?? 0 : 0);
    }
}
