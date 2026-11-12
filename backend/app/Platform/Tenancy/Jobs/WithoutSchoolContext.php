<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Jobs;

use App\Platform\Tenancy\CurrentSchool;
use Closure;

/**
 * Job middleware for `PlatformJob`: no school is set while the job runs, whatever
 * the session carried in, and none is left behind.
 */
final class WithoutSchoolContext
{
    public function handle(object $job, Closure $next): mixed
    {
        $current = app(CurrentSchool::class);
        $current->clear();

        try {
            return $next($job);
        } finally {
            $current->clear();
        }
    }
}
