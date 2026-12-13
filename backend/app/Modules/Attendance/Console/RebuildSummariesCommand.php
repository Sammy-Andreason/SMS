<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Console;

use App\Modules\Attendance\Actions\RebuildMonthlySummaries;
use App\Platform\Tenancy\Console\SchoolCommand;
use App\Platform\Tenancy\Models\School;

/**
 * `attendance:rebuild-summaries --school=<slug>` or `--all-schools`: recounts each school's monthly attendance
 * summaries from the marks (S200). Safe to run at any time; the summaries are a projection.
 */
final class RebuildSummariesCommand extends SchoolCommand
{
    protected $signature = 'attendance:rebuild-summaries';

    protected $description = 'Recount each school\'s monthly attendance summaries from the marks';

    protected function handleForSchool(School $school): int
    {
        app(RebuildMonthlySummaries::class)->all();
        $this->components->info($school->slug.': '.__('attendance.summaries.rebuilt'));

        return self::SUCCESS;
    }
}
