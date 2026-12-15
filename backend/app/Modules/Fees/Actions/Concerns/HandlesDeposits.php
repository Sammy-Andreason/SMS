<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions\Concerns;

use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Fees\Support\DepositNumbers;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Platform\Http\FieldError;
use App\Platform\Numbering\Numbering;
use Closure;
use Illuminate\Support\Str;

/**
 * What the security deposit Actions share (pilot plan B2.2a; design 5.5's lock order, as the payment's):
 * - lockStudent(): the student FOR KEY SHARE, then $between (RecordDeposit makes the student's fee enrolment there, as
 *   RecordPayment does), then every fee enrolment of the student FOR UPDATE (step 4: it serialises all fee work for
 *   the student, a fee payment of theirs included). A student the school does not have is refused
 *   (`student_id`, `fees.deposit.student_not_enrolled`).
 * - heldAccountId(): the account `fees.deposit` points at, or `form`, `fees.deposit.not_set_up` while the school has
 *   no such mapping (ledger:security-deposits gives it one).
 * - nextNumber(): the next `DEP-` number of the financial year the month lock named (after the month, before the
 *   journal's number: Counter order).
 *
 * The using Action holds `ChartAccounts $chart` and `Numbering $numbering`.
 */
trait HandlesDeposits
{
    /** @param  (Closure(): void)|null  $between */
    private function lockStudent(string $studentId, ?Closure $between = null): void
    {
        if (! Str::isUuid($studentId) || FeeEnrolmentLocks::students([$studentId]) === []) {
            throw new FieldError('student_id', 'fees.deposit.student_not_enrolled');
        }
        if ($between !== null) {
            $between();
        }
        FeeEnrolmentLocks::feeEnrolmentsOf([$studentId]);
    }

    private function heldAccountId(): string
    {
        return $this->chart->idForMapping(DepositReceived::HELD) ?? throw new FieldError('form', 'fees.deposit.not_set_up');
    }

    /** $year: the financial year's name, as Periods::lockOpenOrToday() answers it. */
    private function nextNumber(string $year): string
    {
        return $this->numbering->formatted(DepositNumbers::COUNTER, DepositNumbers::FORMAT, $year)->number;
    }
}
