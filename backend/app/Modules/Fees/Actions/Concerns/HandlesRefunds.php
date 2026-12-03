<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions\Concerns;

use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Fees\RefundStatus;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Http\FieldError;

/**
 * What the refund Actions share (C10b, design 5.5): the locks, in the plan's order, and a decision.
 * - A new refund (lockLine()): the line's student FOR KEY SHARE (the refund's foreign keys reach it), every fee
 *   enrolment of the student FOR UPDATE (step 4: it serialises all fee work for the student, ApplyAdvance and
 *   VoidPayment included), then the line's payment FOR UPDATE (step 6: the line-usage trigger locks it at the insert).
 * - An existing refund (lockRefund()): the same student and fee enrolments, then the refund FOR UPDATE and its line's
 *   payment FOR UPDATE (step 6's documents, the refund first), read again: the month (step 7) and the numbers
 *   (step 8) come after, in the Action.
 * - A decision (decide(), through RecordsDecision): locked, refused unless it still waits (`decision`,
 *   `fees.refund.not_submitted`: a second click, or another approver first), asked of the guard and moved to
 *   approved or rejected.
 */
trait HandlesRefunds
{
    use RecordsDecision;

    private static function lockLine(FeePaymentLine $line): void
    {
        FeeEnrolmentLocks::students([$line->student_id]);
        FeeEnrolmentLocks::feeEnrolmentsOf([$line->student_id]);
        FeeEnrolmentLocks::payments([$line->fee_payment_id]);
    }

    private static function lockRefund(FeeRefund $refund): FeeRefund
    {
        // A refund's line and student never change once it is written (the Actions write neither again).
        $line = FeePaymentLine::query()->findOrFail($refund->fee_payment_line_id);
        FeeEnrolmentLocks::students([$line->student_id]);
        FeeEnrolmentLocks::feeEnrolmentsOf([$line->student_id]);
        $locked = FeeRefund::query()->lockForUpdate()->findOrFail($refund->id);
        FeeEnrolmentLocks::payments([$line->fee_payment_id]);
        $locked->setRelation('line', $line);

        return $locked;
    }

    /** A waiting refund decided by the signed-in user: locked, asked of the guard, and moved to $decision's status. */
    private static function decide(ApprovalGuard $guard, FeeRefund $refund, ApprovalDecision $decision, ?string $reason = null): FeeRefund
    {
        $locked = self::lockRefund($refund);
        $decided = self::decideWaiting($guard, $locked, $locked->status === RefundStatus::Submitted, new FieldError('decision', 'fees.refund.not_submitted'),
            $decision, RefundStatus::Approved, RefundStatus::Rejected, $reason);
        self::syncFrom($refund, $decided);

        return $decided;
    }

    /** The caller's $refund given what the Action wrote to its locked copy, so the caller sees the refund as it now is. */
    private static function syncFrom(FeeRefund $refund, FeeRefund $locked): void
    {
        $refund->setRawAttributes($locked->getAttributes(), true);
    }
}
