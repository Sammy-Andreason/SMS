<?php

declare(strict_types=1);

namespace App\Modules\People\Jobs;

use App\Modules\People\Import\ImportContext;
use App\Modules\People\Import\ImportRow;
use App\Modules\People\Import\StudentRowValidator;
use App\Modules\People\Import\StudentSheetReader;
use App\Modules\People\Models\StudentImport;
use App\Modules\People\StudentImportStatus;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Support\Facades\Storage;

/**
 * Reads and checks an uploaded student import (Task 16), in the school it was uploaded in, and saves only the
 * import: validated with its rows (encrypted) and a summary when every row passed, else failed with its errors
 * by row and no rows. The uploaded file is deleted once read, whatever happens. Carries the import's id only.
 */
final class ValidateStudentImport extends ImportJob
{
    public function handle(StudentSheetReader $reader, StudentRowValidator $validator, SchoolClock $clock): void
    {
        $disk = Storage::disk(StudentImport::UPLOAD_DISK);
        $path = StudentImport::uploadPathFor($this->schoolId, $this->importId);

        // The upload is deleted however this ends, also when the import is gone or no longer validating.
        try {
            $import = StudentImport::query()->find($this->importId);

            if ($import === null || $import->status !== StudentImportStatus::Validating) {
                return;
            }

            $read = $disk->exists($path) ? $reader->read($disk->path($path)) : ['errors' => [(string) __('people.import.error.unreadable')], 'rows' => []];
        } finally {
            StudentImport::discardUpload($this->schoolId, $this->importId);
        }

        if ($read['errors'] !== []) {
            $import->fail([1 => $read['errors']]);

            return;
        }

        $rows = array_map(fn (array $row): ImportRow => new ImportRow($row['row'], $row['fields']), $read['rows']);
        $context = ImportContext::forRows($rows);

        $yearProblem = ImportContext::yearProblem($context->year, $clock);
        if ($yearProblem !== null) {
            $import->fail([1 => [$yearProblem]]);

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
            $import->fail($errors);

            return;
        }

        $import->fill([
            'status' => StudentImportStatus::Validated,
            'rows' => $read['rows'],
            'errors' => [],
            // The year the rows were checked against: the commit refuses if another year is current by then.
            'summary' => ['students' => count($rows), ...$context->guardianCounts(), 'academic_year_id' => $context->year?->id],
        ])->save();
    }

    protected function workingStatus(): StudentImportStatus
    {
        return StudentImportStatus::Validating;
    }
}
