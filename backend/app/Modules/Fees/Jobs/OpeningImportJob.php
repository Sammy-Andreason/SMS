<?php

declare(strict_types=1);

namespace App\Modules\Fees\Jobs;

use App\Modules\Fees\Models\FeeOpeningImport;
use App\Modules\Fees\OpeningImportStatus;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Jobs\SchoolJob;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A job working on one opening balances import (C15), on the imports queue, carrying only the import's id (the rows
 * never travel in the payload). One try. When it dies (an exception, a timeout, a killed worker), failed() deletes
 * the upload if it is still there and, in the job's school and under a lock, fails the import if it is still in the
 * job's own status, so the screen does not poll for ever (as the student import's jobs).
 */
abstract class OpeningImportJob extends SchoolJob
{
    public int $tries = 1;

    /** Below the database queue's retry_after (90 s), so a running import is never handed to a second worker. */
    public const int TIMEOUT = 80;

    public int $timeout = self::TIMEOUT;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $importId)
    {
        parent::__construct();
        $this->onQueue(Queues::IMPORTS);
    }

    /** The status the import has while this job works on it. */
    abstract protected function workingStatus(): OpeningImportStatus;

    /** Called by the worker outside the job's middleware: no school is current. */
    public function failed(?Throwable $e): void
    {
        FeeOpeningImport::discardUpload($this->schoolId, $this->importId);
        $school = School::query()->find($this->schoolId);
        if ($school === null) {
            return;
        }

        app(CurrentSchool::class)->run($school, fn () => DB::transaction(function (): void {
            $import = FeeOpeningImport::query()->whereKey($this->importId)->lockForUpdate()->first();
            if ($import?->status === $this->workingStatus()) {
                $import->fail([1 => [(string) __('fees.opening.import.error.stopped')]]);
            }
        }));
    }
}
