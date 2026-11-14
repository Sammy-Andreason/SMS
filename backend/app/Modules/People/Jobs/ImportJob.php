<?php

declare(strict_types=1);

namespace App\Modules\People\Jobs;

use App\Modules\People\Models\StudentImport;
use App\Modules\People\StudentImportStatus;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Jobs\SchoolJob;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A job working on one student import, on the imports queue, carrying only the import's id (the queue's payload is
 * plain text; the rows are not). One try. When it dies (an exception, a timeout, a killed worker), failed() deletes
 * the upload if it is still there and, in the job's school and under a lock, fails the import if it is still in
 * the job's own status, so the screen does not poll for ever; a run that finished is left alone.
 */
abstract class ImportJob extends SchoolJob
{
    public int $tries = 1;

    /** Below the database queue's retry_after (90 s), so a running import is never handed to a second worker. */
    public int $timeout = 80;

    /** A timeout fails the job, so failed() runs instead of leaving the import in progress. */
    public bool $failOnTimeout = true;

    public function __construct(public readonly string $importId)
    {
        parent::__construct();
        $this->onQueue(Queues::IMPORTS);
    }

    /** The status the import has while this job works on it. */
    abstract protected function workingStatus(): StudentImportStatus;

    /** Called by the worker outside the job's middleware: no school is current. */
    public function failed(?Throwable $e): void
    {
        StudentImport::discardUpload($this->schoolId, $this->importId);

        $school = School::query()->find($this->schoolId);
        if ($school === null) {
            return;
        }

        app(CurrentSchool::class)->run($school, fn () => DB::transaction(function (): void {
            $import = StudentImport::query()->whereKey($this->importId)->lockForUpdate()->first();

            if ($import?->status === $this->workingStatus()) {
                $import->fail([1 => [(string) __('people.import.error.stopped')]]);
            }
        }));
    }
}
