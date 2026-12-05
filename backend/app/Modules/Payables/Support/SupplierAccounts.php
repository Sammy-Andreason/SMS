<?php

declare(strict_types=1);

namespace App\Modules\Payables\Support;

use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\ChartAccounts;

/**
 * The accounts Payables' forms offer: a supplier's usual expense account (the live postable expense accounts), and a
 * bill line's account (ChartAccounts::purchaseAccounts(): an expense, or equipment).
 */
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
            $options[$account->id] = $account->label();
        }

        return $options;
    }

    /**
     * @return array<string, string> id => "code name", in code order
     */
    public function billOptions(): array
    {
        $options = [];
        foreach ($this->accounts->purchaseAccounts() as $account) {
            $options[$account->id] = $account->label();
        }

        return $options;
    }
}
