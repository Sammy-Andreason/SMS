<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Jobs;

use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Closure;
use LogicException;

/**
 * Job middleware: sets the job's school (and the Postgres `app.school_id` session
 * setting) before `handle()` and clears both in `finally`. The clear matters:
 * a worker's CurrentSchool is scoped and resets between jobs, but the PDO
 * session is not, and would otherwise carry this school into the next job.
 */
final class WithSchoolContext
{
    public function handle(object $job, Closure $next): mixed
    {
        if (! $job instanceof SchoolJob) {
            throw new LogicException('WithSchoolContext only wraps SchoolJob, got '.$job::class.'.');
        }

        $current = app(CurrentSchool::class);
        $current->set(School::query()->findOrFail($job->schoolId));

        try {
            return $next($job);
        } finally {
            $current->clear();
        }
    }
}
