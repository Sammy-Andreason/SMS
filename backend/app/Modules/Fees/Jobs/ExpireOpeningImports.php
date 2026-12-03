<?php

declare(strict_types=1);

namespace App\Modules\Fees\Jobs;

use App\Modules\Fees\Models\FeeOpeningImport;
use App\Modules\Fees\OpeningImportStatus;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Jobs\SchoolJob;
use Illuminate\Support\Facades\DB;

/**
 * Daily, in one school (scheduled for every active school, ForEachSchool): an opening balances import not committed
 * within DAYS of its upload that still holds something (its rows, its upload on disk, or a validating or committing
 * status a job never finished) is expired: the rows and the upload are deleted (admission numbers and balances), it is
 * failed with the reason "expired" (so its page stops polling), and expired_at is set, so it is expired once. A failed
 * import holding nothing keeps its row errors; committed imports are never touched. Each is locked, so a confirm or a
 * job at the same moment either finishes first or finds it expired. Task 16's rule (ExpireStudentImports), carried
 * over (C15 review I2): a second job, not a generalised one, since each holds its own model, statuses and messages.
 */
final class ExpireOpeningImports extends SchoolJob
{
    /** The schedule entry's name. */
    public const string SCHEDULE = 'fees:expire-opening-imports';

    public const int DAYS = 7;

    public int $tries = 1;

    public function __construct()
    {
        parent::__construct();
        $this->onQueue(Queues::IMPORTS);
    }

    public function handle(): void
    {
        $ids = FeeOpeningImport::query()->where('status', '!=', OpeningImportStatus::Committed)->whereNull('expired_at')
            ->where('created_at', '<', now()->subDays(self::DAYS))->pluck('id');

        foreach ($ids as $id) {
            DB::transaction(function () use ($id): void {
                $import = FeeOpeningImport::query()->whereKey($id)->lockForUpdate()->first();
                if ($import === null || $import->status === OpeningImportStatus::Committed || $import->expired_at !== null) {
                    return;
                }
                if ($import->rows === null && ! $import->hasUpload() && ! $import->status->inProgress()) {
                    return;
                }

                FeeOpeningImport::discardUpload($import->school_id, $import->id);
                $import->fail([1 => [(string) __('fees.opening.import.error.expired')]], ['expired_at' => now()]);
            });
        }
    }
}
