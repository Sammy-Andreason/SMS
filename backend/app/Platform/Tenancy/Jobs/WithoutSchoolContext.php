<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Jobs;

use App\Platform\Tenancy\CurrentSchool;
use Closure;

/**
 * Job middleware for `PlatformJob`: no school is set while the job runs, whatever
 * the session carried in, and the previous school (none, in a worker) is restored after.
 */
final class WithoutSchoolContext
{
    public function handle(object $job, Closure $next): mixed
    {
        $current = app(CurrentSchool::class);
        $previous = $current->get();
        $current->clear();

        try {
            return $next($job);
        } finally {
            if ($previous !== null) {
                $current->set($previous);
            } else {
                $current->clear();
            }
        }
    }
}
