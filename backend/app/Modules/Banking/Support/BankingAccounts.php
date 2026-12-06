<?php

declare(strict_types=1);

namespace App\Modules\Banking\Support;

use App\Modules\Ledger\Contracts\AccountFilter;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\MoneyAccountOption;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;

/**
 * The accounts Banking's screens offer and name (Ledger\Contracts, which a screen may not reach itself): the live money
 * accounts a transfer moves between, the banks an adjustment is made on and its counter accounts (neither money nor
 * control, AccountFilter::counter()), and the name of any account a list shows, archived ones too.
 */
final readonly class BankingAccounts
{
    public function __construct(private MoneyAccounts $money, private ChartAccounts $chart) {}

    /** @return array<string, string> account id => name, every live money account, in code order */
    public function money(): array
    {
        return MoneyAccountOption::labels($this->money->list());
    }

    /** @return array<string, string> account id => name, the live banks */
    public function banks(): array
    {
        return MoneyAccountOption::labels($this->money->list(MoneyKind::Bank));
    }

    /** @return array<string, string> account id => "code name", the accounts an adjustment may be made against */
    public function counters(): array
    {
        $options = [];
        foreach ($this->chart->postable(AccountFilter::counter()) as $account) {
            $options[$account->id] = $account->label();
        }

        return $options;
    }

    /**
     * "code name" of each account $accountIds names, archived ones too (an old transfer's).
     *
     * @param  list<string>  $accountIds
     * @return array<string, string>
     */
    public function labels(array $accountIds): array
    {
        return $this->chart->labels(array_values(array_unique($accountIds)));
    }
}
