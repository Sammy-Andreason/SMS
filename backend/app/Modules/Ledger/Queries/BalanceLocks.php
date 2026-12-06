<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries;

use Illuminate\Support\Facades\DB;

/**
 * The money account balance lock (MoneyAccounts::lockBalance, phase E review I2): a transaction advisory lock per
 * account, keyed by the Ledger, so every module that moves a guarded balance (Payables' petty cash vouchers and cash
 * counts, Banking's transfers) waits on the same key. An advisory lock, not the account's ledger_accounts row: a
 * transaction that posts never write-locks an account row (design 5.5). Held until the caller's transaction ends.
 */
final class BalanceLocks
{
    /** The lock's text key for $accountId (hashed by the database), as a second connection takes it too. */
    public static function key(string $accountId): string
    {
        return 'ledger_money_balance:'.$accountId;
    }

    /** Takes the balance lock of $accountId, waiting for any other holder's transaction to end. */
    public static function lock(string $accountId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', [self::key($accountId)]);
    }
}
