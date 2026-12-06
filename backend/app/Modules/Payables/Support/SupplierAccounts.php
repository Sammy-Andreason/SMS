<?php

declare(strict_types=1);

namespace App\Modules\Payables\Support;

use App\Modules\Ledger\Contracts\AccountFilter;
use App\Modules\Ledger\Contracts\AccountOption;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\ChartAccounts;

/**
 * The accounts Payables' forms offer: a supplier's usual expense account (the live postable expense accounts), and a
 * bill line's account (ChartAccounts::postable() with AccountFilter::purchase(): an expense, or equipment).
 */
final readonly class SupplierAccounts
{
    public function __construct(private ChartAccounts $accounts) {}

    /**
     * @return array<string, string> id => "code name", in code order
     */
    public function expenseOptions(): array
    {
        return self::options($this->accounts->postable(AccountFilter::type(AccountType::Expense)));
    }

    /**
     * @return array<string, string> id => "code name", in code order
     */
    public function billOptions(): array
    {
        return self::options($this->accounts->postable(AccountFilter::purchase()));
    }

    /**
     * "code name" of each account $accountIds names, archived ones too (an old bill's lines).
     *
     * @param  list<string>  $accountIds
     * @return array<string, string>
     */
    public function labels(array $accountIds): array
    {
        return $this->accounts->labels($accountIds);
    }

    /**
     * @param  list<AccountOption>  $accounts
     * @return array<string, string> id => "code name"
     */
    private static function options(array $accounts): array
    {
        $options = [];
        foreach ($accounts as $account) {
            $options[$account->id] = $account->label();
        }

        return $options;
    }
}
