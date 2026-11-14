<?php

declare(strict_types=1);

namespace App\Platform\Database;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * An Action's own transaction, which can be flattened by a caller that already holds one around many Actions.
 *
 * run() is DB::transaction (a savepoint when a transaction is open). Inside flat(), run() calls the callback
 * inline instead. A batch that saves hundreds of rows in one all-or-nothing transaction (the student import's
 * commit) would otherwise open a dozen savepoints per row. Each one that writes holds an XID lock until the top
 * transaction ends, which overflows the backend's subtransaction cache (64) and, at about a thousand rows, the
 * shared lock table. The flattening caller must itself run inside a real transaction or savepoint that a refusal
 * rolls back whole.
 *
 * An Action that retries after a unique violation (it needs the savepoint to carry on) keeps DB::transaction and
 * is never flattened. Flat is opened explicitly, never inferred from the transaction level: tests run inside a
 * wrapping transaction. It is scoped: restored in finally, so it never outlives its callback.
 */
final class Transactions
{
    private static bool $flat = false;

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
        $previous = self::$flat;
        self::$flat = true;

        try {
            return $callback();
        } finally {
            self::$flat = $previous;
        }
    }
}
