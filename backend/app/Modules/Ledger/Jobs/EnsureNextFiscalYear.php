<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Jobs;

use App\Modules\Ledger\Actions\CreateFiscalYear;
use App\Modules\Ledger\Models\FiscalYear;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\Jobs\SchoolJob;
use App\Platform\Tenancy\SchoolClock;

/**
 * Daily, per school with the ledger on (routes/console.php, ForEachSchool): once today is within sixty days of the
 * latest financial year's end, makes the year after it (design 9.1), so a posting never fails for want of a
 * period. A school that missed some days catches up, a year at a time, to sixty days ahead. A school with no year
 * yet (Books setup not done) is left alone: setup makes the first. Idempotent: it checks before creating, and a
 * create that meets another (the setup screen, a second run) stops the run quietly: the year is made.
 */
final class EnsureNextFiscalYear extends SchoolJob
{
    /** The schedule entry's name. */
    public const string SCHEDULE = 'ledger:ensure-next-fiscal-year';

    /** How many days before a year ends the next one is made. */
    public const int DAYS_AHEAD = 60;

    public function handle(CreateFiscalYear $create, SchoolClock $clock): void
    {
        // Compared as dates: today is the school's local day, a year's end a plain date.
        $horizon = $clock->today()->addDays(self::DAYS_AHEAD)->toDateString();

        while (($latest = FiscalYear::query()->orderByDesc('ends_on')->first()) !== null && $latest->ends_on->toDateString() <= $horizon) {
            try {
                $create->handle($latest->ends_on->addDay());
            } catch (FieldError $e) {
                // Someone else made it at the same moment (a second run, the setup screen): met at the constraint,
                // or committed between this read and the Action's own, so the latest year has moved. Not a failure.
                if (in_array($e->messageKey, ['ledger.fiscal_year.overlaps', 'ledger.fiscal_year.not_next'], true)) {
                    return;
                }

                throw $e;
            }
        }
    }
}
