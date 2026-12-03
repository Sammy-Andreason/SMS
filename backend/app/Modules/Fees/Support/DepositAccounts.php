<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\PaymentMethod;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;

/**
 * The money accounts the fees screens offer (Ledger\Contracts\MoneyAccounts, which a screen may not reach itself): the
 * ones RecordPayment takes for a method (C7a ruling: a transfer or a cheque into a bank account, cash into cash on
 * hand, never petty cash), or every one (the payments list's filter and its column), by id, in code order.
 */
final readonly class DepositAccounts
{
    public function __construct(private MoneyAccounts $accounts) {}

    /** @return array<string, string> account id => name; none for a method that is paid into no account */
    public function forMethod(?PaymentMethod $method): array
    {
        $kind = $method?->depositKind();

        return $kind === null ? [] : $this->names($kind);
    }

    /** @return array<string, string> account id => name */
    public function all(): array
    {
        return $this->names(null);
    }

    /** @return array<string, string> */
    private function names(?MoneyKind $kind): array
    {
        return array_column($this->accounts->list($kind), 'name', 'id');
    }
}
