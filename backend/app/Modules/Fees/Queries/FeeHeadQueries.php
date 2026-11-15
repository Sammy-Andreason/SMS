<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use Illuminate\Support\Facades\DB;

/** The fee head list's own lock: raw SQL, so it lives here. */
final class FeeHeadQueries
{
    /**
     * Holds the school's head-list lock (a transaction-scoped advisory lock) until the caller's transaction ends:
     * SaveFeeHead takes it before it reads the last position, so two heads added at once never share one.
     */
    public static function lockHeadList(string $schoolId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['fee_heads:'.$schoolId]);
    }
}
