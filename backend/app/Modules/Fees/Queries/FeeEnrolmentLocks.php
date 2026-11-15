<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use Illuminate\Support\Facades\DB;

/**
 * The two locks a new fee enrolment is made under (transaction-scoped advisory locks, held to the caller's commit):
 * raw SQL, so they live here. Lock order: the school's settings (SaveSetting), then fees-start, then one
 * enrolment's creation, then fee_enrolments rows FOR UPDATE in id order.
 */
final class FeeEnrolmentLocks
{
    /**
     * The school's fees-start lock (ruling C1). SwitchFeesOn takes it before it asks whether the start month is
     * frozen, and EnsureFeeEnrolment before it reads the start month to make the school's first fee enrolments, so a
     * start-page correction and the first fee enrolment never cross: whichever comes second sees what the first
     * committed.
     */
    public static function feesStart(string $schoolId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['fees_start:'.$schoolId]);
    }

    /** One enrolment's creation lock: two first fee enrolments of one enrolment at once make one. */
    public static function creation(string $enrolmentId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['fee_enrolment:'.$enrolmentId]);
    }
}
