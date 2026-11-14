<?php

declare(strict_types=1);

namespace App\Modules\People\Jobs;

use App\Modules\People\Actions\StartStudentImport;
use App\Modules\People\Models\StudentImport;
use App\Modules\People\StudentImportStatus;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Jobs\SchoolJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Daily, in one school (people:expire-imports dispatches one per active school): an import not committed within
 * DAYS of its upload that still holds something (its rows, its upload on disk, or a validating or committing
 * status a job never finished) is expired: the rows and the upload are deleted (both hold CIDs), it is failed
 * with the reason "expired", and expired_at is set, so it is expired once. A failed import holding nothing keeps
 * its row errors; committed imports are never touched. Each is locked, so a confirm or a job at the same moment
 * either finishes first or finds it expired.
 */
final class ExpireStudentImports extends SchoolJob
{
    public const int DAYS = 7;

    public int $tries = 1;

    public function __construct()
    {
        parent::__construct();
        $this->onQueue(Queues::IMPORTS);
    }

    public function handle(): void
    {
        $ids = StudentImport::query()
            ->where('status', '!=', StudentImportStatus::Committed)
            ->whereNull('expired_at')
            ->where('created_at', '<', now()->subDays(self::DAYS))
            ->pluck('id');

        $disk = Storage::disk(StartStudentImport::DISK);

        foreach ($ids as $id) {
            DB::transaction(function () use ($id, $disk): void {
                $import = StudentImport::query()->whereKey($id)->lockForUpdate()->first();

                if ($import === null || $import->status === StudentImportStatus::Committed || $import->expired_at !== null) {
                    return;
                }

                $path = StartStudentImport::path($import);
                $holdsFile = $disk->exists($path);

                if ($import->rows === null && ! $holdsFile && ! $import->status->inProgress()) {
                    return;
                }

                $disk->delete($path);
                $import->fill([
                    'status' => StudentImportStatus::Failed,
                    'rows' => null,
                    'errors' => [1 => [(string) __('people.import.error.expired')]],
                    'expired_at' => now(),
                ])->save();
            });
        }
    }
}
