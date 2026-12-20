<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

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

    /**
     * Holds $accountId's balance lock until the transaction ends (a transaction advisory lock keyed by the Ledger; lock
     * order step 5, "the money account's balance lock"): every writer that checks a guarded balance before it moves it
     * (a petty cash voucher, a cash count, Banking's transfer out of a float or the void of a top-up) takes it first, so
     * two of them never take the balance below nothing between them. A plain post that is not checked need not take it.
     * Throws Platform\Database\NotInTransaction outside a transaction, where the lock would end with the statement.
     */
    public function lockBalance(string $accountId): void;

    /**
     * The cash guard's lock (full test walk 2, Major 1; the owner's ruling, which widens the ruling over plan note M7
     * from the petty cash floats to cash on hand): lockBalance() on $accountId when it is a live cash on hand or petty
     * cash account, the accounts money may not leave beyond what they hold; whether it is one. A bank account takes no
     * lock and is never checked (an overdraft is real).
     */
    public function lockCash(string $accountId): bool;

    /**
     * What can leave $accountId on $from without any day from $from onward ending below nothing: the lowest end-of-day
     * balance from $from on (AccountTotals::dailyMovements()->lowest(), the balance the day before $from included; plan
     * E4, M7: a float never ends a day below nothing), and nothing when that is below nothing already. Asked under
     * lockCash() or lockBalance(), so what it reads cannot move meanwhile, by a writer that names the figure in its
     * refusal (a petty cash voucher, a transfer and its void, a cash bill payment, a cash refund).
     */
    public function canLeave(string $accountId, CarbonImmutable $from): Money;
}
