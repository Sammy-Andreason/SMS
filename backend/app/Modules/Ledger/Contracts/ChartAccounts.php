<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/**
 * What other modules may ask of the current school's chart of accounts. Archived accounts are never returned:
 * idForSystemKey and idForMapping give null for one, and postable() and isPostable() leave them out. A group
 * (not postable) is never postable. An id of another school's account is unknown here (row-level security).
 */
interface ChartAccounts
{
    /** The tag AccountUsage implementations carry. */
    public const string USAGE_TAG = 'ledger.account_usage';

    /** The live account with this system key (`fees.income.tuition`), if any. */
    public function idForSystemKey(string $key): ?string;

    /** The live account this mapping key (`fees.receivable`) points at, if any. */
    public function idForMapping(string $key): ?string;

    /**
     * The live postable accounts of $type, in code order, for pickers.
     *
     * @return list<AccountOption>
     */
    public function postable(AccountType $type): array;

    /** Whether $accountId is a live postable account of the school (and of $type, when given). */
    public function isPostable(string $accountId, ?AccountType $type = null): bool;
}
