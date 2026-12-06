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

    /**
     * Whether $accountId is a live money account of the school (and of $kind, or of one of the kinds listed, when given).
     * An empty list names no kind at all, a programming error (LogicException), never "no account" (E4 re-review N4).
     *
     * @param  MoneyKind|non-empty-list<MoneyKind>|null  $kind
     */
    public function isMoneyAccount(string $accountId, MoneyKind|array|null $kind = null): bool;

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
     * $kind (one of the kinds listed, when a list; any kind when null). An empty list is refused as isMoneyAccount()
     * refuses it.
     *
     * @param  MoneyKind|non-empty-list<MoneyKind>|null  $kind
     *
     * @throws FieldError
     */
    public function assertTakes(string $accountId, MoneyKind|array|null $kind, FieldError $invalid, FieldError $wrongKind): void;
}
