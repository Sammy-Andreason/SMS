<?php

use App\Modules\People\Console\ExpireStudentImportsCommand;
use App\Platform\Identity\Jobs\PruneLoginCodes;
use Illuminate\Support\Facades\Schedule;

// The schedule. No entry does work inline: each is a job (PlatformJob or SchoolJob), or a SchoolCommand that only
// dispatches one SchoolJob per active school (a SchoolJob carries one school), so the work runs on a worker with
// the right school context or none.
Schedule::job(new PruneLoginCodes)->daily();
// people:expire-imports: one ExpireStudentImports job per active school.
Schedule::command(ExpireStudentImportsCommand::class, ['--all-schools'])->daily();
