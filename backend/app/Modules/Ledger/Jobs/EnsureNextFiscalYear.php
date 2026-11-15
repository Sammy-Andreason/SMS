<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Jobs;

use App\Modules\Ledger\Actions\CreateFiscalYear;
use App\Modules\Ledger\Actions\FiscalYearAlreadyMade;
use App\Platform\Tenancy\Jobs\SchoolJob;
use App\Platform\Tenancy\SchoolClock;

/**
 * Daily, per school with the ledger on (routes/console.php): while the latest financial year ends within sixty days
 * of today, makes the year after it (design 9.1; CreateFiscalYear::ensureAhead, which Books setup runs too), so a
 * posting never fails for want of a period; a dormant school catches up a year at a time. A school with no year yet is left to Books setup. Idempotent: a year another run
 * made first (FiscalYearAlreadyMade) ends the run quietly.
 */
final class EnsureNextFiscalYear extends SchoolJob
{
    public const string SCHEDULE = 'ledger:ensure-next-fiscal-year';

    public const int DAYS_AHEAD = CreateFiscalYear::DAYS_AHEAD;

    public function handle(CreateFiscalYear $create, SchoolClock $clock): void
    {
        try {
            $create->ensureAhead($clock->today());
        } catch (FiscalYearAlreadyMade) {
            return;
        }
    }
}
