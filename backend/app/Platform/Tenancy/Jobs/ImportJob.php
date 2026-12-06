<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Jobs;

use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A job working on one import row of a module (the student import, the opening balances import, a bank statement),
 * on the imports queue, carrying only the import's id (the rows never travel in the payload). One try. When it dies
 * (an exception, a timeout, a killed worker), failed() first clears what it left outside the database (discard(): an
 * upload waiting on disk), then, in the job's school and in a transaction, lets the module mark the import stopped
 * (stopped(): under a lock, only if it is still in the job's own status, so a run that finished is left alone), so
 * the person who imported sees why on the screen rather than a screen polling for ever.
 */
abstract class ImportJob extends SchoolJob
{
    public int $tries = 1;

    /** Below the database queue's retry_after (90 s), so a running import is never handed to a second worker. */
    public const int TIMEOUT = 80;

    public int $timeout = self::TIMEOUT;

    /** A timeout fails the job, so failed() runs instead of leaving the import in progress. */
    public bool $failOnTimeout = true;

    public function __construct(public readonly string $importId)
    {
        parent::__construct();
        $this->onQueue(Queues::IMPORTS);
    }

    /**
     * Marks the import stopped if it is still this job's to finish. Runs in the job's school, inside a transaction.
     */
    abstract protected function stopped(): void;

    /** Clears what the job leaves outside the database when it dies (an upload on disk); nothing by default. */
    protected function discard(): void {}

    /** Called by the worker outside the job's middleware: no school is current, so it sets the job's own. */
    public function failed(?Throwable $e): void
    {
        $this->discard();

        $school = School::query()->find($this->schoolId);
        if ($school === null) {
            return;
        }

        app(CurrentSchool::class)->run($school, fn () => DB::transaction(fn () => $this->stopped()));
    }
}
