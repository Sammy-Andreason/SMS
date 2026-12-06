<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

use App\Platform\Http\FieldError;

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

    /**
     * Their names by id, in code order; of $kind only, when given (what a picker offers).
     *
     * @return array<string, string>
     */
    public function names(?MoneyKind $kind = null): array;

    /**
     * The one check an Action runs on a money account it posts to (Fees' payments and refunds, Payables' payments):
     * refused with $invalid unless it is a live money account of the school, asked first because an archived or
     * non-postable account would otherwise reach the lines trigger as a raw error; then with $wrongKind unless it is of
     * $kind (any kind when null).
     *
     * @throws FieldError
     */
    public function assertTakes(string $accountId, ?MoneyKind $kind, FieldError $invalid, FieldError $wrongKind): void;
}
