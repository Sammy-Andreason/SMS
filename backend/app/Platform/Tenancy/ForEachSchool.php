<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\Jobs\SchoolJob;
use App\Platform\Tenancy\Models\School;
use Closure;

/**
 * The scheduled fan-out (fees design 9.1): one job per active school, in that school's context, optionally only where
 * a module is on. The active schools come from the global schools table; whether the module is on is asked inside
 * each school (ActiveSchools, CurrentSchool::run), between transactions, so no tenant table is read across schools
 * (plan N6). A school that fails is reported and skipped.
 */
final class ForEachSchool
{
    /**
     * @param  class-string<SchoolJob>  $job
     * @param  list<mixed>  $arguments  the job's constructor arguments
     * @param  (Closure(): bool)|null  $when  the job's own condition, asked in each school's context after the module
     *                                        check (a job due at a local hour, and not yet run that day)
     * @return int how many jobs were queued
     */
    public static function dispatch(string $job, ?string $moduleKey = null, array $arguments = [], ?Closure $when = null): int
    {
        $queued = 0;

        ActiveSchools::each(function (School $school) use ($job, $moduleKey, $arguments, $when, &$queued): void {
            if ($moduleKey !== null && ! app(SchoolModules::class)->isOn($moduleKey)) {
                return;
            }
            if ($when !== null && ! $when()) {
                return;
            }

            $job::dispatch(...$arguments);
            $queued++;
        });

        return $queued;
    }
}
