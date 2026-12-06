<?php

declare(strict_types=1);

namespace App\Modules\Payables\Queries;

use Illuminate\Support\Facades\DB;

/**
 * Payables' transaction advisory locks (plan M7; lock order step 5, written down in Actions\Concerns\LocksBills).
 * pettyCash() serialises every voucher of one float: the balance a voucher is checked against is read after the lock,
 * so two vouchers at once never overdraw the float between them (Review Focus 8). An advisory lock, not the float's
 * ledger_accounts row: a transaction that posts never write-locks an account row (design 5.5). Held until the caller's
 * transaction ends.
 */
final class PayablesLocks
{
    /** The lock's text key for the float $accountId (hashed by the database), as a second connection takes it too. */
    public static function pettyCashKey(string $accountId): string
    {
        return 'payables_petty_cash:'.$accountId;
    }

    /** Takes the petty cash lock of the float $accountId, waiting for any other holder's transaction to end. */
    public static function pettyCash(string $accountId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', [self::pettyCashKey($accountId)]);
    }
}
