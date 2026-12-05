<?php

declare(strict_types=1);

namespace App\Modules\Payables\Support;

use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\ChartAccounts;

/** The accounts a supplier's form offers as its usual expense account: the live postable expense accounts. */
final readonly class SupplierAccounts
{
    public function __construct(private ChartAccounts $accounts) {}

    /**
     * @return array<string, string> id => "code name", in code order
     */
    public function expenseOptions(): array
    {
        $options = [];
        foreach ($this->accounts->postable(AccountType::Expense) as $account) {
            $options[$account->id] = $account->code.' '.$account->name;
        }

        return $options;
    }
}
