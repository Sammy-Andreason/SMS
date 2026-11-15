<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Jobs;

use App\Platform\Notifications\SmsUsage;
use App\Platform\Tenancy\Jobs\SchoolJob;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Support\Facades\Log;

/**
 * Nightly, per school (ForEachSchool): works this month's SMS usage out again from the deliveries, writes it, and
 * logs a warning if the meter had drifted. Derived data, so safe to run any number of times.
 */
final class RebuildSmsUsageJob extends SchoolJob
{
    public function __construct()
    {
        parent::__construct();
    }

    public function handle(SmsUsage $usage, SchoolClock $clock): void
    {
        $month = $usage->monthOf($clock->now());
        $stored = $usage->stored($month);
        $rebuilt = $usage->rebuild($month);

        if ($stored !== $rebuilt) {
            Log::warning('SMS usage differed from the deliveries and was rebuilt.', [
                'school_id' => $this->schoolId,
                'month' => $month->toDateString(),
                'stored' => $stored,
                'rebuilt' => $rebuilt,
            ]);
        }
    }
}
