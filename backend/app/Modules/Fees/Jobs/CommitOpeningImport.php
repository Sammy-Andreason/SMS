<?php

declare(strict_types=1);

namespace App\Modules\Fees\Jobs;

use App\Modules\Fees\Actions\EnsureFeeEnrolment;
use App\Modules\Fees\Actions\RecordOpeningArrears;
use App\Modules\Fees\Actions\RecordOpeningCredit;
use App\Modules\Fees\Actions\RecordOpeningDeposit;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Import\OpeningRow;
use App\Modules\Fees\Import\OpeningRowRefused;
use App\Modules\Fees\Import\OpeningRowValidator;
use App\Modules\Fees\Models\FeeOpeningImport;
use App\Modules\Fees\OpeningImportStatus;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Fees\Queries\NewestEnrolments;
use App\Modules\Fees\Support\OpeningBalancesLock;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\People\Models\Enrolment;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Records a confirmed opening balances import (C15), in the school it was uploaded in, in one transaction under a lock
 * on the import: only an import ConfirmOpeningImport marked committing, with no errors and its rows still held, so a
 * second run does nothing. As its uploader, while they may still set fees up (their access resolved afresh, as a
 * queued report run's; D33), refused on the header row otherwise. Then every row through RecordOpeningArrears or
 * RecordOpeningCredit, and its deposit through RecordOpeningDeposit (pilot plan B2.3), all or none (their Actions run
 * flat inside one savepoint, as the student import's), then the
 * rows purged and the import committed. A row an Action refuses fails the import on that row, everything rolled back;
 * the switch-over month closed before the lock (at the check, or between it and the lock: review M1) fails it on the
 * header row, `fees.opening.locked`.
 *
 * Lock order (design 5.5; C4 re-review N2): before any row is written, every row's student FOR KEY SHARE (in id
 * order, together), each one's newest enrolment FOR SHARE, their fee enrolments made (EnsureFeeEnrolment: the
 * fees-start and creation locks before any row lock), every fee enrolment of them FOR UPDATE, and the switch-over
 * month; only then the rows, each given its enrolment as locked (review M4: no row looks for it again), the rows with
 * a credit or a deposit first (each the opening number, then the journal's) and the arrears-only rows after (the
 * journal's only); within a row its credit, then its deposit, then its arrears. So the opening counter is always
 * first taken before the journal's (Counter order), also in a file with arrears and deposits but no credit (ruling
 * R105: the brief's "arrears, then its deposit" would take the journal's number first).
 */
final class CommitOpeningImport extends OpeningImportJob
{
    public function handle(RecordOpeningArrears $arrears, RecordOpeningCredit $credits, RecordOpeningDeposit $deposits, EnsureFeeEnrolment $ensure, OpeningBalancesLock $lock, Periods $periods, SchoolAccess $access, CurrentSchool $current): void
    {
        DB::transaction(function () use ($arrears, $credits, $deposits, $ensure, $lock, $periods, $access, $current): void {
            $import = FeeOpeningImport::query()->whereKey($this->importId)->lockForUpdate()->first();
            $rows = $import?->rows;
            if ($import === null || $import->status !== OpeningImportStatus::Committing || $rows === null || $import->errors !== []) {
                return;
            }

            $uploader = User::query()->find($import->uploaded_by_user_id);
            if ($uploader === null || ! $access->resolve($uploader, $current->require())->can(FeesPermission::SETUP)) {
                $import->fail([1 => [(string) __('fees.opening.import.error.not_allowed')]]);

                return;
            }

            try {
                // Its own savepoint, as the student import's: a refused row takes every row's writes back with it.
                DB::transaction(fn () => Transactions::flat(function () use ($rows, $arrears, $credits, $deposits, $ensure, $lock, $periods, $uploader): void {
                    $switchOver = self::openMonth($lock);
                    $read = OpeningRowValidator::read($rows, $switchOver);
                    $enrolments = self::lockAll($read, $ensure, $periods, $switchOver);
                    usort($read, fn (OpeningRow $a, OpeningRow $b): int => [! $a->takesOpeningNumber(), $a->row] <=> [! $b->takesOpeningNumber(), $b->row]);
                    $description = (string) __('fees.opening.import.description');
                    foreach ($read as $row) {
                        $enrolment = $enrolments[$row->studentId];
                        // The row's not billed is marked once, by its first write; a refusal of its deposit is named on that column.
                        $notBilled = $row->notBilled;
                        $onDeposit = false;
                        try {
                            if ($row->isCredit() && $row->amount !== null) {
                                $credits->write($row->studentId, $row->amount, null, $notBilled, $uploader->id, $enrolment);
                                $notBilled = false;
                            }
                            if ($row->deposit !== null) {
                                $onDeposit = true;
                                $deposits->write($row->studentId, $row->deposit, null, $notBilled, $uploader->id, $enrolment);
                                [$onDeposit, $notBilled] = [false, false];
                            }
                            if ($row->isArrears() && $row->amount !== null && $row->dueOn !== null) {
                                $arrears->write($row->studentId, null, $row->amount, $row->dueOn, $description, $notBilled, $uploader->id, $enrolment);
                            }
                        } catch (FieldError $refused) {
                            throw self::refused($row, $refused, $onDeposit);
                        }
                    }
                }));
            } catch (OpeningRowRefused $e) {
                $import->fail([$e->row => [$e->reason]]);

                return;
            }

            $import->fill(['status' => OpeningImportStatus::Committed, 'rows' => null, 'committed_at' => now()])->save();
        });
    }

    /** The switch-over date while its month is open, or the header row's refusal. */
    private static function openMonth(OpeningBalancesLock $lock): CarbonImmutable
    {
        try {
            return $lock->open();
        } catch (FieldError $refused) {
            throw new OpeningRowRefused(1, $refused->message());
        }
    }

    /**
     * Every row's locks before any row is written (above); each row's student's enrolment, as locked, by student id.
     * A student gone or with no enrolment, or whose fee enrolment cannot be made, is refused on their row; the month
     * closed by the time it is locked, on the header row.
     *
     * @param  list<OpeningRow>  $rows
     * @return array<string, Enrolment>
     */
    private static function lockAll(array $rows, EnsureFeeEnrolment $ensure, Periods $periods, CarbonImmutable $switchOver): array
    {
        $byStudent = array_column(array_map(fn (OpeningRow $row): array => ['id' => $row->studentId, 'row' => $row], $rows), 'row', 'id');
        ksort($byStudent);
        $studentIds = array_keys($byStudent);
        $found = array_flip(FeeEnrolmentLocks::students($studentIds));
        $newest = NewestEnrolments::forStudents($studentIds);

        $enrolments = [];
        foreach ($byStudent as $studentId => $row) {
            if (! isset($found[$studentId])) {
                throw new OpeningRowRefused($row->row, OpeningRowValidator::invalid('admission_no', (string) __('fees.opening.import.error.unknown_student')));
            }
            $id = ($newest[$studentId] ?? null)->id ?? throw new OpeningRowRefused($row->row, OpeningRowValidator::invalid('admission_no', (string) __('fees.opening.no_enrolment')));
            $enrolments[$studentId] = Enrolment::query()->whereKey($id)->sharedLock()->firstOrFail();
        }
        foreach ($enrolments as $studentId => $enrolment) {
            try {
                $ensure->handle($enrolment);
            } catch (FieldError $refused) {
                throw self::refused($byStudent[$studentId], RecordOpeningArrears::ensureRefused($refused, 'student_id'));
            }
        }
        FeeEnrolmentLocks::feeEnrolmentsOf($studentIds);

        try {
            $periods->lockOpen($switchOver);
        } catch (FieldError) {
            // Closed between the check and the lock (review M1): still the lock's answer, not a stopped job.
            throw new OpeningRowRefused(1, (string) __('fees.opening.locked'));
        }

        return $enrolments;
    }

    /**
     * An Action's refusal on $row, named by the sheet's column (a refusal of the whole entry by its message alone); of
     * its deposit ($deposit), the amount and a deposit entered already are the deposit column's.
     */
    private static function refused(OpeningRow $row, FieldError $refused, bool $deposit = false): OpeningRowRefused
    {
        $column = match (true) {
            $deposit && ($refused->field === 'amount' || $refused->messageKey === 'fees.deposit.opening.already_entered') => 'deposit',
            $refused->field === 'student_id', $refused->field === 'enrolment_id' => 'admission_no',
            $refused->field === 'amount' => $row->isCredit() ? 'credit_amount' : 'owed_amount',
            $refused->field === 'not_billed', $refused->field === 'original_due_on' => $refused->field,
            default => null,
        };

        return new OpeningRowRefused($row->row, $column === null ? $refused->message() : OpeningRowValidator::invalid($column, $refused->message()));
    }

    protected function workingStatus(): OpeningImportStatus
    {
        return OpeningImportStatus::Committing;
    }
}
