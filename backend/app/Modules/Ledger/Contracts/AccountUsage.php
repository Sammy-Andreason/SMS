<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/**
 * A module that points at ledger accounts (a fee head at its income account) tells the ledger whether it uses one,
 * so ArchiveAccount never archives an account still in use. Implementations are tagged `ledger.account_usage`
 * (ChartAccounts::USAGE_TAG) in their module's provider; Fees implements it in C1. Asked in the current school.
 */
interface AccountUsage
{
    public function usesAccount(string $accountId): bool;
}
