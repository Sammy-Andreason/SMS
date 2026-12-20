<?php

declare(strict_types=1);

namespace App\Modules\People\Jobs;

use App\Modules\People\Import\ImportContext;
use App\Modules\People\Import\ImportRow;
use App\Modules\People\Import\RowRefused;
use App\Modules\People\Import\StudentRowImporter;
use App\Modules\People\Models\StudentImport;
use App\Modules\People\StudentImportStatus;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Database\Transactions;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Saves a confirmed student import (Task 16), in the school it was uploaded in, in one transaction under a lock on
 * the import: only an import ConfirmStudentImport marked committing, with no errors and its rows still held, so a
 * second run (or a second job) does nothing. Every row goes through StudentRowImporter (SaveStudent,
 * SaveStudentGuardians, EnrolStudent) into its section of the current year, joining on the row's joining date, or
 * with none on the school's today kept within that year (AcademicYear::clamp). Then the stored rows are purged and the import is committed.
 *
 * Refused (nothing saved, the import failed, rows purged): no current year any more, the school's today past its
 * last day, or another year current than the one the rows were validated against (each on the header row), or a row
 * an Action refuses (on that row; everything before it is rolled back too).
 */
final class CommitStudentImport extends ImportJob
{
    public function handle(StudentRowImporter $importer, SchoolClock $clock): void
    {
        DB::transaction(function () use ($importer, $clock): void {
            $import = StudentImport::query()->whereKey($this->importId)->lockForUpdate()->first();

            // Decrypted once.
            $rows = $import?->rows;
            if ($import === null || $import->status !== StudentImportStatus::Committing || $rows === null || $import->errors !== []) {
                return;
            }

            $year = AcademicYear::current();
            $validatedFor = $import->summary['academic_year_id'] ?? null;
            $problem = ImportContext::yearProblem($year, $clock, is_string($validatedFor) ? $validatedFor : '');
            if ($year === null || $problem !== null) {
                $import->fail([1 => [$problem ?? (string) __('people.import.error.no_current_year')]]);

                return;
            }

            try {
                // Its own savepoint: a refused row takes every row's writes back with it, and the import still
                // records why. Inside it the rows' Actions run flat (Transactions): this savepoint is the only one
                // they need, and a dozen per row would overflow the subtransaction cache and, near a thousand rows,
                // the lock table.
                DB::transaction(fn () => Transactions::flat(function () use ($rows, $year, $importer, $clock): void {
                    $sections = ImportContext::sectionsOf($year);
                    $on = CarbonImmutable::parse($year->clamp($clock->today()->toDateString()));

                    foreach ($rows as $stored) {
                        $row = new ImportRow($stored['row'], $stored['fields']);
                        $importer->import($row, ImportContext::sectionFor($row, $sections), $on);
                    }
                }));
            } catch (RowRefused $e) {
                $import->fail([$e->row => [$e->reason]]);

                return;
            }

            $import->fill(['status' => StudentImportStatus::Committed, 'rows' => null, 'committed_at' => now()])->save();
        });
    }

    protected function workingStatus(): StudentImportStatus
    {
        return StudentImportStatus::Committing;
    }
}
