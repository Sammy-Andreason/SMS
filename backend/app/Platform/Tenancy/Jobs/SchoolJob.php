<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Jobs;

use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * A queued job that works inside one school. The school is captured when the job
 * is constructed (so dispatching with no school set throws) and travels in the
 * payload; `WithSchoolContext` applies it around `handle()`. Subclasses must call
 * `parent::__construct()`.
 *
 * Queue names live in `Queues`. Dispatched after commit, so a rolled-back
 * transaction never leaves a job behind.
 */
abstract class SchoolJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** The source of truth for the job's school; the `Context` copy is only for logs. */
    public readonly string $schoolId;

    public function __construct()
    {
        $this->schoolId = app(CurrentSchool::class)->require()->id;
        $this->afterCommit();
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new WithSchoolContext];
    }
}
