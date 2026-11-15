<?php

declare(strict_types=1);

namespace App\Platform\Reporting\Jobs;

use App\Platform\Reporting\Actions\RunReport;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Jobs\SchoolJob;
use App\Platform\Tenancy\Models\School;
use Throwable;

/**
 * Writes one queued report run's file (fees design 8.2, 10: keyed by report_runs.id). Queued by ExportReport after
 * its transaction commits. Safe to run twice: RunReport claims the run first, and skips one already claimed. One
 * try; when the job dies (an exception, a timeout, a killed worker), failed() fails the run if it is still queued
 * or running, so the screen does not poll for ever.
 */
final class RunReportJob extends SchoolJob
{
    public int $tries = 1;

    /** Below the reports connection's retry_after (600 s), so a running report is never handed to a second worker. */
    public int $timeout = 540;

    /** A timeout fails the job, so failed() runs instead of leaving the run running. */
    public bool $failOnTimeout = true;

    public function __construct(public readonly string $runId)
    {
        parent::__construct();
        $this->onConnection(Queues::REPORTS_CONNECTION);
        $this->onQueue(Queues::REPORTS);
    }

    public function handle(RunReport $run): void
    {
        $run->handle($this->runId);
    }

    /** Called by the worker outside the job's middleware: no school is current. */
    public function failed(?Throwable $e): void
    {
        $school = School::query()->find($this->schoolId);
        if ($school === null) {
            return;
        }

        app(CurrentSchool::class)->run($school, fn () => app(RunReport::class)->abandon($this->runId, $e));
    }
}
