<?php

declare(strict_types=1);

namespace App\Modules\People\Jobs;

use App\Modules\People\Models\StudentImport;
use App\Modules\People\StudentImportStatus;
use App\Platform\Tenancy\Jobs\ImportJob as PlatformImportJob;

/**
 * A job working on one student import (Platform\Tenancy\Jobs\ImportJob: the imports queue, one try, failed() in the
 * job's school). When it dies it deletes the upload if it is still there and fails the import if it is still in the
 * job's own status, so the screen does not poll for ever; a run that finished is left alone.
 */
abstract class ImportJob extends PlatformImportJob
{
    /** The status the import has while this job works on it. */
    abstract protected function workingStatus(): StudentImportStatus;

    protected function discard(): void
    {
        StudentImport::discardUpload($this->schoolId, $this->importId);
    }

    protected function stopped(): void
    {
        $import = StudentImport::query()->whereKey($this->importId)->lockForUpdate()->first();

        if ($import?->status === $this->workingStatus()) {
            $import->fail([1 => [(string) __('people.import.error.stopped')]]);
        }
    }
}
