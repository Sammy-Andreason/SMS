<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\ChartAccounts;

/**
 * The accounts a fee head may point at, for the head form (a screen reaches the ledger only through its own module):
 * the chart's live postable income accounts, the concession account included (a contra-income one).
 */
final readonly class HeadAccounts
{
    /** The template's concession account (D8), every head's by default. */
    public const string CONCESSIONS = 'fees.concessions';

    public function __construct(private ChartAccounts $accounts) {}

    /** @return array<string, string> account id => "code name", in code order */
    public function options(): array
    {
        $options = [];
        foreach ($this->accounts->postable(AccountType::Income) as $account) {
            $options[$account->id] = "{$account->code} {$account->name}";
        }

        return $options;
    }

    /** The live concession account of the template, if the chart still has it. */
    public function defaultConcessionAccount(): ?string
    {
        return $this->accounts->idForSystemKey(self::CONCESSIONS);
    }
}
