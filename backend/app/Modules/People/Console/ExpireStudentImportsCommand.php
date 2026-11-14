<?php

declare(strict_types=1);

namespace App\Modules\People\Console;

use App\Modules\People\Jobs\ExpireStudentImports;
use App\Platform\Tenancy\Console\SchoolCommand;
use App\Platform\Tenancy\Models\School;

/**
 * `people:expire-imports --all-schools` (scheduled daily) or `--school=<slug>`: queues ExpireStudentImports in each
 * school, so the work runs on a worker in that school's context.
 */
final class ExpireStudentImportsCommand extends SchoolCommand
{
    protected $signature = 'people:expire-imports';

    protected $description = 'Expire student imports not committed within 7 days (rows purged)';

    protected function handleForSchool(School $school): int
    {
        ExpireStudentImports::dispatch();

        return self::SUCCESS;
    }
}
