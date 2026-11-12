<?php

declare(strict_types=1);

namespace Tests\Fixtures\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;

/** Canary: queued without extending SchoolJob or PlatformJob. Never dispatched. */
class BadQueuedJob implements ShouldQueue
{
    public function handle(): void {}
}
