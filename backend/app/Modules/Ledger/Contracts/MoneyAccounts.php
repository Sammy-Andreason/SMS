<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/**
 * The current school's money accounts (amendment A1): live, postable accounts with a money kind. Archived ones are
 * never offered or accepted.
 */
interface MoneyAccounts
{
    /**
     * In code order; of $kind only, when given.
     *
     * @return list<MoneyAccountOption>
     */
    public function list(?MoneyKind $kind = null): array;

    /** Whether $accountId is a live money account of the school (and of $kind, when given). */
    public function isMoneyAccount(string $accountId, ?MoneyKind $kind = null): bool;
}
