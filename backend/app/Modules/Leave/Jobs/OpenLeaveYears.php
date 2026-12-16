<?php

declare(strict_types=1);

namespace App\Modules\Leave\Jobs;

use App\Modules\Leave\Ledger\OpenLeaveYear;
use App\Modules\Leave\Models\LeaveYearOpening;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Modules\Leave\Support\StartingLeaveTypes;
use App\Platform\Tenancy\Jobs\SchoolJob;

/**
 * Daily at 00:30 (routes/console.php, every active school; plan L2, T20, T21): seeds the starting leave types for a
 * school with none (T50); then, only in a school that has opened a leave year at least once (its first is a deliberate
 * "Grant now", GrantLeaveYear), opens the current leave year for every staff member not archived who has joined. So
 * each new leave year opens on its first day, a joiner on the day they join, and a type added mid-year the next night.
 * Each person is their own transaction; a second run the same day changes nothing.
 */
final class OpenLeaveYears extends SchoolJob
{
    /** The schedule entry's name. */
    public const string SCHEDULE = 'leave:open-leave-years';

    public function handle(StartingLeaveTypes $types, OpenLeaveYear $open, LeavePolicies $policies): void
    {
        $types->seedIfNone();

        if (! LeaveYearOpening::query()->exists()) {
            return;
        }

        $open->everyone($policies->currentYear());
    }
}
