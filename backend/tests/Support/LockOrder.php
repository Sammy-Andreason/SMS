<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * The row locks an Action takes, in the order it takes them (design 5.5): every locking select of $work as "table
 * mode" (`fee_enrolments update`), a run of one lock once. The counters and the triggers' own locks are not in the
 * query log, so they are not seen.
 */
final class LockOrder
{
    /** @return list<string> */
    public static function record(Closure $work): array
    {
        $seen = [];
        // A listener cannot be removed again: only what it saw while $work ran is kept.
        DB::listen(function (QueryExecuted $query) use (&$seen): void {
            if (preg_match('/for (key share|share|update)\s*$/', $query->sql, $match) === 1 && preg_match('/from "(\w+)"/', $query->sql, $table) === 1) {
                $seen[] = "{$table[1]} {$match[1]}";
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
