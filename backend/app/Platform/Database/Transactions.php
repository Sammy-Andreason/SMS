<?php

declare(strict_types=1);

namespace App\Platform\Database;

use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * An Action's own transaction, which can be flattened by a caller that already holds one around many Actions.
 *
 * run() is DB::transaction (a savepoint when a transaction is open). Inside flat(), run() calls the callback
 * inline instead. A batch that saves hundreds of rows in one all-or-nothing transaction (the student import's
 * commit) would otherwise open a dozen savepoints per row. Each one that writes holds an XID lock until the top
 * transaction ends, which overflows the backend's subtransaction cache (64) and, at about a thousand rows, the
 * shared lock table. The flattening caller must itself run inside a real transaction or savepoint that a refusal
 * rolls back whole; flat() refuses to run with no transaction open.
 *
 * An Action that retries after a unique violation (it needs the savepoint to carry on) keeps DB::transaction and
 * is never flattened. Flat is opened explicitly, never inferred from the transaction level: tests run inside a
 * wrapping transaction. It is scoped: restored in finally, so it never outlives its callback.
 *
 * inTransaction() is the one answer to "does the caller hold a transaction of its own?" for every guard that needs
 * it (flat(), a school switch, Numbering, the last-admin check). It counts from a baseline: 0, except in tests,
 * where it is the wrapping transaction's level, so a test sees what production would.
 */
final class Transactions
{
    private static bool $flat = false;

    private static int $baseline = 0;

    /** Tests only (their wrapper transaction is the baseline). Anywhere else it would switch every guard off. */
    public static function useTestBaseline(int $level): void
    {
        if (! app()->runningUnitTests()) {
            throw new LogicException('The transaction baseline can be moved only while running tests.');
        }

        self::$baseline = $level;
    }

    public static function inTransaction(): bool
    {
        return DB::transactionLevel() > self::$baseline;
    }

    /**
     * Throws NotInTransaction unless the caller holds a transaction of its own: for a call whose writes or locks
     * must last as long as its caller's document's transaction. $caller names the call in the message.
     */
    public static function requireTransaction(string $caller): void
    {
        if (! self::inTransaction()) {
            throw NotInTransaction::make($caller);
        }
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public static function run(Closure $callback): mixed
    {
        return self::$flat ? $callback() : DB::transaction($callback);
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public static function flat(Closure $callback): mixed
    {
        // With no transaction open, the Actions it flattens would each commit on their own: never all or nothing.
        if (! self::inTransaction()) {
            throw new LogicException('Transactions::flat() runs only inside a transaction that a refusal rolls back.');
        }

        $previous = self::$flat;
        self::$flat = true;

        try {
            return $callback();
        } finally {
            self::$flat = $previous;
        }
    }
}
