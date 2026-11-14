<?php

declare(strict_types=1);

namespace App\Modules\People\Jobs;

use App\Modules\People\Actions\StartStudentImport;
use App\Modules\People\Import\ImportContext;
use App\Modules\People\Import\ImportRow;
use App\Modules\People\Import\StudentRowValidator;
use App\Modules\People\Import\StudentSheetReader;
use App\Modules\People\Models\StudentImport;
use App\Modules\People\StudentImportStatus;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Jobs\SchoolJob;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Reads and checks an uploaded student import (Task 16), in the school it was uploaded in, and saves only the
 * import: validated with its rows (encrypted) and a summary when every row passed, else failed with its errors
 * by row and no rows. The uploaded file is deleted once read, whatever happens. Carries the import's id only.
 */
final class ValidateStudentImport extends SchoolJob
{
    public int $tries = 1;

    public function __construct(public readonly string $importId)
    {
        parent::__construct();
        $this->onQueue(Queues::IMPORTS);
    }

    public function handle(StudentSheetReader $reader, StudentRowValidator $validator): void
    {
        $import = StudentImport::query()->find($this->importId);

        if ($import === null || $import->status !== StudentImportStatus::Validating) {
            return;
        }

        $disk = Storage::disk(StartStudentImport::DISK);
        $path = StartStudentImport::path($import);

        try {
            $read = $disk->exists($path) ? $reader->read($disk->path($path)) : ['errors' => [(string) __('people.import.error.unreadable')], 'rows' => []];
        } finally {
            $disk->delete($path);
        }

        if ($read['errors'] !== []) {
            self::markFailed($import, [1 => $read['errors']]);

            return;
        }

        $rows = array_map(fn (array $row): ImportRow => new ImportRow($row['row'], $row['fields']), $read['rows']);
        $context = ImportContext::forRows($rows);

        if ($context->year === null) {
            self::markFailed($import, [1 => [(string) __('people.import.error.no_current_year')]]);

            return;
        }

        $errors = [];
        foreach ($read['rows'] as $row) {
            $messages = $validator->validate($row['fields'], $row['row'], $context);
            if ($messages !== []) {
                $errors[$row['row']] = $messages;
            }
        }

        if ($errors !== []) {
            self::markFailed($import, $errors);

            return;
        }

        $import->fill([
            'status' => StudentImportStatus::Validated,
            'rows' => $read['rows'],
            'errors' => [],
            'summary' => ['students' => count($rows), ...$context->guardianCounts()],
        ])->save();
    }

    /** Not left validating when the job dies (the screen would poll for ever). */
    public function failed(?Throwable $e): void
    {
        $school = School::query()->find($this->schoolId);

        if ($school !== null) {
            app(CurrentSchool::class)->run($school, function (): void {
                $import = StudentImport::query()->find($this->importId);
                if ($import?->status === StudentImportStatus::Validating) {
                    self::markFailed($import, [1 => [(string) __('people.import.error.stopped')]]);
                }
            });
        }
    }

    /**
     * @param  array<int, list<string>>  $errors
     */
    private static function markFailed(StudentImport $import, array $errors): void
    {
        $import->fill(['status' => StudentImportStatus::Failed, 'rows' => null, 'errors' => $errors])->save();
    }
}
