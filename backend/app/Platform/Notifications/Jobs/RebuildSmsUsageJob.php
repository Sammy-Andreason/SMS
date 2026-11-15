<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Jobs;

use App\Platform\Notifications\SmsUsage;
use App\Platform\Tenancy\Jobs\SchoolJob;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Support\Facades\Log;

/**
 * Nightly, per school (sms:rebuild-usage --all-schools): works this month's and last month's SMS usage out again
 * from the deliveries, writes them, and logs a warning for each that had drifted. Last month is checked too, so the
 * sends of a month's last evening are verified once the month has ended. Derived data: safe to run any number of
 * times.
 */
final class RebuildSmsUsageJob extends SchoolJob
{
    public function handle(SmsUsage $usage, SchoolClock $clock): void
    {
        $month = $usage->monthOf($clock->now());

        foreach ([$month->subMonth(), $month] as $each) {
            ['stored' => $stored, 'rebuilt' => $rebuilt] = $usage->rebuild($each);

            if ($stored !== $rebuilt) {
                Log::warning('SMS usage differed from the deliveries and was rebuilt.', [
                    'school_id' => $this->schoolId,
                    'month' => $each->toDateString(),
                    'stored' => $stored,
                    'rebuilt' => $rebuilt,
                ]);
            }
        }
    }
}
