<?php

declare(strict_types=1);

namespace App\Modules\Payables\Support;

use App\Modules\Ledger\Contracts\MoneyAccountOption;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Payables\PayMethod;

/**
 * The money accounts the pay screen offers (Ledger\Contracts\MoneyAccounts, which a screen may not reach itself): the
 * live ones a payment by a method leaves (PayMethod::accountKind(): a bank for a transfer or a cheque, cash on hand for
 * cash), by id, in code order; and the name of any of them (the payments list and a payment's page). And the petty cash
 * floats a voucher is spent from, and the accounts a cash count is of (petty cash and cash on hand; E4).
 */
final readonly class PaymentAccounts
{
    public function __construct(private MoneyAccounts $accounts) {}

    /** @return array<string, string> account id => name */
    public function forMethod(PayMethod $method): array
    {
        return MoneyAccountOption::labels($this->accounts->list($method->accountKind()));
    }

    /** @return array<string, string> account id => name, every live money account */
    public function all(): array
    {
        return MoneyAccountOption::labels($this->accounts->list());
    }

    /** @return array<string, string> account id => name, the live petty cash floats */
    public function pettyCash(): array
    {
        return MoneyAccountOption::labels($this->accounts->list(MoneyKind::PettyCash));
    }

    /** @return array<string, string> account id => name, the live accounts a cash count is of: petty cash, then cash on hand */
    public function counted(): array
    {
        return MoneyAccountOption::labels($this->accounts->list(MoneyKind::PettyCash)) + MoneyAccountOption::labels($this->accounts->list(MoneyKind::Cash));
    }
}
