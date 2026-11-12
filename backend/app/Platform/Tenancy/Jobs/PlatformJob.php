<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * A queued job that is explicitly school-less. It may touch only global tables:
 * tenant tables read empty under row-level security. `WithoutSchoolContext`
 * guarantees no school is set while it runs.
 */
abstract class PlatformJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct()
    {
        $this->afterCommit();
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new WithoutSchoolContext];
    }
}
