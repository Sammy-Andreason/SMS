<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\Jobs\SchoolJob;
use App\Platform\Tenancy\Models\School;

/**
 * The scheduled fan-out (fees design 9.1): one job per active school, in that school's context, optionally only where
 * a module is on. The active schools come from the global schools table; whether the module is on is asked inside
 * each school (CurrentSchool::run), between transactions, so no tenant table is read across schools (plan N6).
 */
final class ForEachSchool
{
    /**
     * @param  class-string<SchoolJob>  $job
     * @param  list<mixed>  $arguments  the job's constructor arguments
     * @return int how many jobs were queued
     */
    public static function dispatch(string $job, ?string $moduleKey = null, array $arguments = []): int
    {
        $current = app(CurrentSchool::class);
        $current->assertCanSwitch('fan out to every school');
        $queued = 0;

        foreach (School::query()->where('is_active', true)->orderBy('slug')->get() as $school) {
            $queued += $current->run($school, function () use ($job, $moduleKey, $arguments): int {
                if ($moduleKey !== null && ! app(SchoolModules::class)->isOn($moduleKey)) {
                    return 0;
                }

                $job::dispatch(...$arguments);

                return 1;
            });
        }

        return $queued;
    }
}
