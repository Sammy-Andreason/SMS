<?php

declare(strict_types=1);

namespace App\Modules\Payables\Support;

use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Payables\PayMethod;

/**
 * The money accounts the pay screen offers (Ledger\Contracts\MoneyAccounts, which a screen may not reach itself): the
 * live ones a payment by a method leaves (PayMethod::accountKind(): a bank for a transfer or a cheque, cash on hand for
 * cash), by id, in code order; and the name of any of them (the payments list and a payment's page).
 */
final readonly class PaymentAccounts
{
    public function __construct(private MoneyAccounts $accounts) {}

    /** @return array<string, string> account id => name */
    public function forMethod(PayMethod $method): array
    {
        return array_column($this->accounts->list($method->accountKind()), 'name', 'id');
    }

    /** @return array<string, string> account id => name, every live money account */
    public function all(): array
    {
        return array_column($this->accounts->list(), 'name', 'id');
    }
}
