<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * The row locks an Action takes, in the order it takes them (design 5.5): every locking select of $work as "table
 * mode" (`fee_enrolments update`), a run of one lock once, and a bank journal number's lock (design 5.5 step 6a,
 * FeeEnrolmentLocks::bankReference()) as `bank reference`. The counters and the triggers' own locks are not in the
 * query log, so they are not seen. With $balances, a money account's balance lock (MoneyAccounts::lockBalance(), the
 * cash guard's) is listed too, as `cash balance` (full test fix review M5); off unless asked, so the orders pinned
 * before it stay as they read.
 */
final class LockOrder
{
    /** The text key every bank journal number's lock starts with (FeeEnrolmentLocks::bankReferenceKey()). */
    private const string BANK_REFERENCE = 'fees_bank_ref:';

    /** The text key every money account balance lock starts with (Ledger's BalanceLocks::key()). */
    private const string BALANCE = 'ledger_money_balance:';

    /** @return list<string> */
    public static function record(Closure $work, bool $balances = false): array
    {
        $seen = [];
        // A listener cannot be removed again: only what it saw while $work ran is kept.
        DB::listen(function (QueryExecuted $query) use (&$seen, $balances): void {
            if (preg_match('/for (key share|share|update)\s*$/', $query->sql, $match) === 1 && preg_match('/from "(\w+)"/', $query->sql, $table) === 1) {
                $seen[] = "{$table[1]} {$match[1]}";
            } elseif (str_contains($query->sql, 'pg_advisory_xact_lock') && is_string($query->bindings[0] ?? null) && str_starts_with($query->bindings[0], self::BANK_REFERENCE)) {
                $seen[] = 'bank reference';
            } elseif ($balances && str_contains($query->sql, 'pg_advisory_xact_lock') && is_string($query->bindings[0] ?? null) && str_starts_with($query->bindings[0], self::BALANCE)) {
                $seen[] = 'cash balance';
            }
        });
        $work();

        $locks = [];
        foreach ($seen as $lock) {
            if (end($locks) !== $lock) {
                $locks[] = $lock;
            }
        }

        return $locks;
    }
}
