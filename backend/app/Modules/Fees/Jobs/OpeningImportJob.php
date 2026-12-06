<?php

declare(strict_types=1);

namespace App\Modules\Fees\Jobs;

use App\Modules\Fees\Models\FeeOpeningImport;
use App\Modules\Fees\OpeningImportStatus;
use App\Platform\Tenancy\Jobs\ImportJob;

/**
 * A job working on one opening balances import (C15; Platform\Tenancy\Jobs\ImportJob: the imports queue, one try,
 * failed() in the job's school). When it dies it deletes the upload if it is still there and fails the import if it
 * is still in the job's own status, so the screen does not poll for ever (as the student import's jobs).
 */
abstract class OpeningImportJob extends ImportJob
{
    /** The status the import has while this job works on it. */
    abstract protected function workingStatus(): OpeningImportStatus;

    protected function discard(): void
    {
        FeeOpeningImport::discardUpload($this->schoolId, $this->importId);
    }

    protected function stopped(): void
    {
        $import = FeeOpeningImport::query()->whereKey($this->importId)->lockForUpdate()->first();
        if ($import?->status === $this->workingStatus()) {
            $import->fail([1 => [(string) __('fees.opening.import.error.stopped')]]);
        }
    }
}
