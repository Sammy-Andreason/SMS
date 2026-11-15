<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use Illuminate\Support\Facades\DB;

/** The fees start month's own lock (ruling C1): raw SQL, so it lives here. */
final class FeesStartLock
{
    /**
     * Holds the school's fees-start lock (a transaction-scoped advisory lock) until the caller's transaction ends.
     * SwitchFeesOn takes it before it asks whether the start month is frozen, and EnsureFeeEnrolment before it reads
     * the start month to make a fee enrolment, so a start-page correction and the first fee enrolment never cross:
     * whichever comes second sees what the first committed.
     */
    public static function hold(string $schoolId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['fees_start:'.$schoolId]);
    }
}
