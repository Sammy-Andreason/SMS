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

    /** The mapping key of Opening balance equity (3900), which opening balances post against (design 3.16). */
    public const string OPENING_EQUITY = 'ledger.opening_equity';

    /** The live account with this system key (`fees.income.tuition`), if any. */
    public function idForSystemKey(string $key): ?string;

    /** The live account this mapping key (`fees.receivable`) points at, if any. */
    public function idForMapping(string $key): ?string;

    /**
     * idForMapping() for several keys in one read: key => account id, leaving out a key with no live account.
     *
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    public function idsForMappings(array $keys): array;

    /**
     * The live postable accounts $filter lets through, in code order, for pickers.
     *
     * @return list<AccountOption>
     */
    public function postable(AccountFilter $filter): array;

    /** Whether $accountId is a live postable account of the school that $filter lets through (any, when null). */
    public function isPostable(string $accountId, ?AccountFilter $filter = null): bool;

    /**
     * isPostable(), and the live postable row held FOR SHARE until the transaction ends: a module that points a
     * record at the account (C1's fee head, a bill's line) re-checks it this way inside its own transaction, so
     * ArchiveAccount, which locks the row FOR UPDATE before its checks, waits for it and then sees the account in use.
     * Lock order step 5a (an account the user chose, FOR SHARE). Throws Platform\Database\NotInTransaction outside a
     * transaction, where the lock would end with the statement.
     */
    public function lockPostable(string $accountId, ?AccountFilter $filter = null): bool;

    /**
     * "code name" of each of $accountIds the school has, archived or not, by id (a bill's page names the account of
     * an old line though it was archived since: E2a review m6). An id the school does not have is left out.
     *
     * @param  list<string>  $accountIds
     * @return array<string, string>
     */
    public function labels(array $accountIds): array;
}
