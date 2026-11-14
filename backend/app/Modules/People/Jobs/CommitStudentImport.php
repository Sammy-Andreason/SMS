<?php

declare(strict_types=1);

namespace App\Modules\People\Jobs;

use App\Modules\People\Import\ImportContext;
use App\Modules\People\Import\ImportRow;
use App\Modules\People\Import\RowRefused;
use App\Modules\People\Import\StoppedImport;
use App\Modules\People\Import\StudentRowImporter;
use App\Modules\People\Models\StudentImport;
use App\Modules\People\StudentImportStatus;
use App\Platform\Database\Transactions;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Jobs\SchoolJob;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Saves a confirmed student import (Task 16), in the school it was uploaded in, in one transaction under a lock on
 * the import: only an import ConfirmStudentImport marked committing, with no errors and its rows still held, so a
 * second run (or a second job) does nothing. Every row goes through StudentRowImporter (SaveStudent,
 * SaveStudentGuardians, EnrolStudent) into its section of the current year, joining on the school's today kept
 * within that year (AcademicYear::clamp). Then the stored rows are purged and the import is committed.
 *
 * Refused (nothing saved, the import failed, rows purged): no current year any more, the school's today past its
 * last day, or another year current than the one the rows were validated against (each on the header row), or a row
 * an Action refuses (on that row; everything before it is rolled back too).
 */
final class CommitStudentImport extends SchoolJob
{
    public int $tries = 1;

    /** Below the database queue's retry_after (90 s), so a running import is never handed to a second worker. */
    public int $timeout = 80;

    /** A timeout fails the job, so failed() marks the import failed instead of leaving it in progress. */
    public bool $failOnTimeout = true;

    public function __construct(public readonly string $importId)
    {
        parent::__construct();
        $this->onQueue(Queues::IMPORTS);
    }

    public function handle(StudentRowImporter $importer, SchoolClock $clock): void
    {
        DB::transaction(function () use ($importer, $clock): void {
            $import = StudentImport::query()->whereKey($this->importId)->lockForUpdate()->first();

            if ($import === null || $import->status !== StudentImportStatus::Committing || $import->rows === null || $import->errors !== []) {
                return;
            }

            $year = ImportContext::currentYear();
            $yearProblem = ImportContext::yearProblem($year, $clock)
                ?? ($year?->id !== ($import->summary['academic_year_id'] ?? null) ? (string) __('people.import.error.year_changed') : null);
            if ($year === null || $yearProblem !== null) {
                self::markFailed($import, [1 => [$yearProblem ?? (string) __('people.import.error.no_current_year')]]);

                return;
            }

            try {
                // Its own savepoint: a refused row takes every row's writes back with it, and the import still
                // records why. Inside it the rows' Actions run flat (Transactions): this savepoint is the only one
                // they need, and a dozen per row would overflow the subtransaction cache and, near a thousand rows,
                // the lock table.
                DB::transaction(fn () => Transactions::flat(function () use ($import, $year, $importer, $clock): void {
                    $sections = ImportContext::sectionsOf($year);
                    $on = CarbonImmutable::parse($year->clamp($clock->today()->toDateString()));

                    foreach ($import->rows ?? [] as $stored) {
                        $row = new ImportRow($stored['row'], $stored['fields']);
                        $importer->import($row, $sections[ImportContext::sectionKey($row->get('class'), $row->get('section'))] ?? null, $on);
                    }
                }));
            } catch (RowRefused $e) {
                self::markFailed($import, [$e->row => [$e->reason]]);

                return;
            }

            $import->fill(['status' => StudentImportStatus::Committed, 'rows' => null, 'committed_at' => now()])->save();
        });
    }

    /** Not left committing when the job dies: nothing was saved (the transaction rolled back). */
    public function failed(?Throwable $e): void
    {
        StoppedImport::fail($this->schoolId, $this->importId, StudentImportStatus::Committing);
    }

    /**
     * @param  array<int, list<string>>  $errors
     */
    private static function markFailed(StudentImport $import, array $errors): void
    {
        $import->fill(['status' => StudentImportStatus::Failed, 'rows' => null, 'errors' => $errors])->save();
    }
}
