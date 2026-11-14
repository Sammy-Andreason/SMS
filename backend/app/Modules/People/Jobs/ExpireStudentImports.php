<?php

declare(strict_types=1);

namespace App\Modules\People\Jobs;

use App\Modules\People\Models\StudentImport;
use App\Modules\People\StudentImportStatus;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Jobs\SchoolJob;
use Illuminate\Support\Facades\DB;

/**
 * Daily, in one school (people:expire-imports dispatches one per active school): an import validated or failed but
 * not committed within DAYS of its upload is expired: its rows are purged (they hold CIDs), it is failed with the
 * reason "expired", and expired_at is set, so it is expired once. Imports being worked on, and committed ones, are
 * left alone. Each is locked, so a confirm at the same moment either commits first or finds it expired.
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
            ->whereIn('status', [StudentImportStatus::Validated, StudentImportStatus::Failed])
            ->whereNull('expired_at')
            ->where('created_at', '<', now()->subDays(self::DAYS))
            ->pluck('id');

        foreach ($ids as $id) {
            DB::transaction(function () use ($id): void {
                $import = StudentImport::query()->whereKey($id)->lockForUpdate()->first();

                if ($import === null || ! in_array($import->status, [StudentImportStatus::Validated, StudentImportStatus::Failed], true) || $import->expired_at !== null) {
                    return;
                }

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
