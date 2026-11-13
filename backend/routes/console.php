<?php

use App\Platform\Identity\Jobs\PruneLoginCodes;
use Illuminate\Support\Facades\Schedule;

// The schedule. Every entry is a job (PlatformJob or SchoolJob), never inline work, so it runs on a worker with
// the right school context or none.
Schedule::job(new PruneLoginCodes)->daily();
