<?php

declare(strict_types=1);

namespace App\Platform\Reporting\Jobs;

use App\Platform\Reporting\Actions\RunReport;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Jobs\SchoolJob;

/**
 * Writes one queued report run's file (fees design 8.2, 10: keyed by report_runs.id). Queued by ExportReport after
 * its transaction commits. Safe to run twice: RunReport claims the run first, and skips one already claimed.
 */
final class RunReportJob extends SchoolJob
{
    /** A failed run is recorded on the run, not retried. */
    public int $tries = 1;

    public function __construct(public readonly string $runId)
    {
        parent::__construct();
        $this->onQueue(Queues::REPORTS);
    }

    public function handle(RunReport $run): void
    {
        $run->handle($this->runId);
    }
}
