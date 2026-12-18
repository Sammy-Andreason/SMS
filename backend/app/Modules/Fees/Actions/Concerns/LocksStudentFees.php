<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions\Concerns;

use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Platform\Http\FieldError;
use Closure;
use Illuminate\Support\Str;

/**
 * A student's fee work locked as the security deposit Actions take it (pilot plan B2.2a, B2.4b; design 5.5's lock
 * order, as the payment's): the student FOR KEY SHARE, then every fee enrolment of the student FOR UPDATE (step 4: it
 * serialises all fee work for the student, a fee payment, a deposit's void and a release included).
 * - lockStudent(): for a student named by a form; one the school does not have is refused (`student_id`,
 *   `fees.deposit.student_not_enrolled`). $between runs between the two locks (RecordDeposit makes the student's fee
 *   enrolment there, as RecordPayment does).
 * - lockStudentRows(): for a student read from a row of the school's (a deposit, a release), no refusal.
 */
trait LocksStudentFees
{
    /** @param  (Closure(): void)|null  $between */
    private static function lockStudent(string $studentId, ?Closure $between = null): void
    {
        if (! Str::isUuid($studentId) || FeeEnrolmentLocks::students([$studentId]) === []) {
            throw new FieldError('student_id', 'fees.deposit.student_not_enrolled');
        }
        if ($between !== null) {
            $between();
        }
        FeeEnrolmentLocks::feeEnrolmentsOf([$studentId]);
    }

    private static function lockStudentRows(string $studentId): void
    {
        FeeEnrolmentLocks::students([$studentId]);
        FeeEnrolmentLocks::feeEnrolmentsOf([$studentId]);
    }
}
