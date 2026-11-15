<?php

use App\Modules\People\Console\ExpireStudentImportsCommand;
use App\Platform\Identity\Jobs\PruneLoginCodes;
use App\Platform\Notifications\Console\RebuildSmsUsageCommand;
use Illuminate\Support\Facades\Schedule;

// The schedule. No entry does work inline: each is a job (PlatformJob or SchoolJob), a SchoolCommand that only
// dispatches one SchoolJob per active school (a SchoolJob carries one school), or a ForEachSchool fan-out that only
// queues one SchoolJob per active school (with its module on), so the work runs on a worker with the right school
// context or none.
Schedule::job(new PruneLoginCodes)->daily();
// people:expire-imports: one ExpireStudentImports job per active school.
Schedule::command(ExpireStudentImportsCommand::class, ['--all-schools'])->daily();
// sms:rebuild-usage: one RebuildSmsUsageJob per active school, checking the SMS meter against the deliveries.
Schedule::command(RebuildSmsUsageCommand::class, ['--all-schools'])->dailyAt('01:00');
