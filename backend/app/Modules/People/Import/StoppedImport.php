<?php

declare(strict_types=1);

namespace App\Modules\People\Import;

use App\Modules\People\Actions\StartStudentImport;
use App\Modules\People\Models\StudentImport;
use App\Modules\People\StudentImportStatus;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * For an import job's failed() hook, which the worker calls outside the job's middleware (no school current):
 * in the job's school, marks the import failed if it is still in $while, so the screen does not poll for ever.
 * Read again under a lock: a run still holding the import finishes first, and one that finished is left alone.
 * The upload, if a validation never got to delete it, is deleted whatever the import's state.
 */
final class StoppedImport
{
    public static function fail(string $schoolId, string $importId, StudentImportStatus $while): void
    {
        $school = School::query()->find($schoolId);

        if ($school === null) {
            return;
        }

        Storage::disk(StartStudentImport::DISK)->delete(StartStudentImport::pathFor($schoolId, $importId));

        app(CurrentSchool::class)->run($school, fn () => DB::transaction(function () use ($importId, $while): void {
            $import = StudentImport::query()->whereKey($importId)->lockForUpdate()->first();

            if ($import?->status === $while) {
                $import->fill(['status' => StudentImportStatus::Failed, 'rows' => null, 'errors' => [1 => [(string) __('people.import.error.stopped')]]])->save();
            }
        }));
    }
}
