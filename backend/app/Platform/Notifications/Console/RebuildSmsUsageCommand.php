<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Console;

use App\Platform\Notifications\Jobs\RebuildSmsUsageJob;
use App\Platform\Tenancy\Console\SchoolCommand;
use App\Platform\Tenancy\Models\School;

/**
 * `sms:rebuild-usage --all-schools` (scheduled nightly) or `--school=<slug>`: queues RebuildSmsUsageJob in each
 * school, so the rebuild runs on a worker in that school's context.
 */
final class RebuildSmsUsageCommand extends SchoolCommand
{
    protected $signature = 'sms:rebuild-usage';

    protected $description = 'Check each school\'s monthly SMS usage against its deliveries, and rebuild it';

    protected function handleForSchool(School $school): int
    {
        RebuildSmsUsageJob::dispatch();

        return self::SUCCESS;
    }
}
