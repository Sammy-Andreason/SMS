<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Jobs;

use App\Modules\Ledger\Actions\CreateFiscalYear;
use App\Modules\Ledger\Actions\FiscalYearAlreadyMade;
use App\Modules\Ledger\Models\FiscalYear;
use App\Platform\Tenancy\Jobs\SchoolJob;
use App\Platform\Tenancy\SchoolClock;

/**
 * Daily, per school with the ledger on (routes/console.php): while the latest financial year ends within sixty days
 * of today, makes the year after it (design 9.1), so a posting never fails for want of a period; a dormant school
 * catches up a year at a time. A school with no year yet is left to Books setup. Idempotent: a year another run
 * made first (FiscalYearAlreadyMade) ends the run quietly.
 */
final class EnsureNextFiscalYear extends SchoolJob
{
    public const string SCHEDULE = 'ledger:ensure-next-fiscal-year';

    public const int DAYS_AHEAD = 60;

    public function handle(CreateFiscalYear $create, SchoolClock $clock): void
    {
        // Compared as dates: today is the school's local day, a year's end a plain date.
        $horizon = $clock->today()->addDays(self::DAYS_AHEAD)->toDateString();
        $latest = FiscalYear::query()->orderByDesc('ends_on')->first();

        try {
            while ($latest !== null && $latest->ends_on->toDateString() <= $horizon) {
                $latest = $create->handle($latest->ends_on->addDay());
            }
        } catch (FiscalYearAlreadyMade) {
            return;
        }
    }
}
