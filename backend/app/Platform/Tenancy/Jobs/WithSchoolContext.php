<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Jobs;

use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Closure;
use LogicException;

/**
 * Job middleware: sets the job's school (and the Postgres `app.school_id` session
 * setting) before `handle()` and restores the previous school in `finally`. In a worker
 * that is no school, which matters: CurrentSchool is scoped and resets between jobs,
 * but the PDO session does not, and would otherwise carry this school into the next
 * job. Run inline (sync connection) it gives the caller its own school back.
 */
final class WithSchoolContext
{
    public function handle(object $job, Closure $next): mixed
    {
        if (! $job instanceof SchoolJob) {
            throw new LogicException('WithSchoolContext only wraps SchoolJob, got '.$job::class.'.');
        }

        // run() restores whatever school was current before (none, in a real worker; the caller's, inline).
        return app(CurrentSchool::class)->run(
            School::query()->findOrFail($job->schoolId),
            fn (): mixed => $next($job),
        );
    }
}
