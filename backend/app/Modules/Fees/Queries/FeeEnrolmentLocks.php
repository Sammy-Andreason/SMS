<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The locks of a student's fee work, in the plan's order, in one place (design 5.5): the students FOR KEY SHARE
 * (students(): a charge or payment writer, ruling I7), the People enrolment FOR SHARE (the caller's), the two locks a
 * new fee enrolment is made under (feesStart(), creation(): transaction-scoped advisory locks, raw SQL), then every
 * fee enrolment of the students FOR UPDATE in id order (feeEnrolmentsOf(), step 4). An Action that adds allocations
 * to payments that already exist locks those fee_payments rows next (step 6); a payment or deposit with a bank journal
 * number takes that number's lock (bankReference(), step 6a); then the period and any number.
 */
final class FeeEnrolmentLocks
{
    /**
     * The school's fees-start lock (ruling C1). SwitchFeesOn takes it before it asks whether the start month is
     * frozen, and EnsureFeeEnrolment before it reads the start month to make the school's first fee enrolments, so a
     * start-page correction and the first fee enrolment never cross: whichever comes second sees what the first
     * committed.
     */
    public static function feesStart(string $schoolId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['fees_start:'.$schoolId]);
    }

    /**
     * The lock's text key for a bank journal number ($referenceKey, as compared: Calculation\BankRefKey) into
     * $accountId (hashed by the database), as a second connection takes it too.
     */
    public static function bankReferenceKey(string $schoolId, string $accountId, string $referenceKey): string
    {
        return "fees_bank_ref:{$schoolId}:{$accountId}:{$referenceKey}";
    }

    /**
     * A bank journal number's lock (B2.2a review F1): RecordPayment and RecordDeposit take it for a number that is not a
     * cheque's, after the fee enrolments (and a payment's statement line) and before the month (design 5.5 step 6a),
     * and only then read whether the number stands on another document. Two writers for different students hold
     * different fee enrolments, so without it both could read nothing and record one transfer twice; with it the second
     * waits, then sees what the first committed. Held until the transaction ends.
     */
    public static function bankReference(string $schoolId, string $accountId, string $referenceKey): void
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', [self::bankReferenceKey($schoolId, $accountId, $referenceKey)]);
    }

    /** One enrolment's creation lock: two first fee enrolments of one enrolment at once make one. */
    public static function creation(string $enrolmentId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['fee_enrolment:'.$enrolmentId]);
    }

    /**
     * $studentIds' rows FOR KEY SHARE, in id order (the foreign key of what the caller inserts takes it anyway;
     * taken first, it is in People's student-then-enrolment order). Returns the ids found, in id order, so the
     * caller can refuse one it does not see.
     *
     * @param  list<string>  $studentIds
     * @return list<string>
     */
    public static function students(array $studentIds): array
    {
        return array_values(Student::query()->whereIn('id', $studentIds)->orderBy('id')->lock('for key share')->get(['id'])->map(fn (Student $student): string => $student->id)->all());
    }

    /**
     * Every fee enrolment of $studentIds FOR UPDATE, in id order (design 5.5 step 4): it serialises all fee work for
     * a student, whichever of their enrolments it is about.
     *
     * @param  list<string>  $studentIds
     * @return Collection<int, FeeEnrolment>
     */
    public static function feeEnrolmentsOf(array $studentIds): Collection
    {
        return FeeEnrolment::query()->whereIn('enrolment_id', Enrolment::query()->whereIn('student_id', $studentIds)->select('id'))
            ->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * $paymentIds' rows FOR UPDATE, in id order (design 5.5 step 6): an Action that adds allocations to payments that
     * already exist (advance applied, C9's releases) takes them after the fee enrolments and before the month, since
     * the line-usage trigger locks the line's payment at each allocation insert. Two siblings sharing one payment
     * have different fee enrolments, so without it one run would hold the journal counter waiting for the payment
     * row while the other held the row waiting for the counter. The order is the SQL's; $paymentIds may repeat.
     *
     * @param  list<string>  $paymentIds
     */
    public static function payments(array $paymentIds): void
    {
        if ($paymentIds !== []) {
            FeePayment::query()->whereIn('id', array_values(array_unique($paymentIds)))->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }
}
