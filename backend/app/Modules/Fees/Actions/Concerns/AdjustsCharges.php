<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions\Concerns;

use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Database\Transactions;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

/**
 * What the Actions that cancel or write off a charge share (C10a, design 5.5, 5.3):
 * - the locks: the charge's student FOR KEY SHARE (a charge or adjustment writer: the over-settlement trigger and
 *   the release's foreign keys reach it), then every fee enrolment of the student FOR UPDATE (step 4: it serialises
 *   all fee work for the student, and the adjustment trigger locks the charge's own one anyway); for a decision,
 *   then the request FOR UPDATE (with step 6's documents), read again and refused unless it still waits (a second
 *   click, or another approver first, finds it decided);
 * - a decision (decide(), through RecordsDecision, as DecidesConcession::decide() is for concessions);
 * - the form's id and the one-open-request rule: an id made when none is sent, one that is no UUID refused; the
 *   write in its own transaction, answered after a rollback (FormId), and a second open request, which the partial
 *   index refuses when two are saved at once, answered as the select-first refusal (`charge`,
 *   `fees.adjustment.open_request`). Never under Transactions::flat: the answer needs the rollback.
 */
trait AdjustsCharges
{
    use RecordsDecision;

    private static function lockCharge(FeeCharge $charge): void
    {
        FeeEnrolmentLocks::students([$charge->student_id]);
        FeeEnrolmentLocks::feeEnrolmentsOf([$charge->student_id]);
    }

    private static function lockRequest(FeeAdjustmentRequest $request): FeeAdjustmentRequest
    {
        self::lockCharge($request->charge);
        $locked = FeeAdjustmentRequest::query()->lockForUpdate()->findOrFail($request->id);

        return $locked->status === AdjustmentRequestStatus::Submitted ? $locked : throw new FieldError('decision', 'fees.adjustment.not_submitted');
    }

    /** A waiting request decided by the signed-in user: locked, asked of the guard, and moved to $decision's status. */
    private static function decide(ApprovalGuard $guard, FeeAdjustmentRequest $request, ApprovalDecision $decision, ?string $reason = null): FeeAdjustmentRequest
    {
        $status = $decision === ApprovalDecision::Approved ? AdjustmentRequestStatus::Approved : AdjustmentRequestStatus::Rejected;

        return self::recordDecision($guard, self::lockRequest($request), $decision, ['status' => $status], $reason);
    }

    /** A charge waits for one decision at a time: refused while a request of it is submitted. */
    private static function noOpenRequest(?FeeAdjustmentRequest $open): void
    {
        if ($open !== null) {
            throw new FieldError('charge', 'fees.adjustment.open_request');
        }
    }

    /** The form's id: $id when it is a UUID (else refused with $invalid), or a new one when none is sent. */
    private static function formId(?string $id, FieldError $invalid): string
    {
        if ($id !== null && ! Str::isUuid($id)) {
            throw $invalid;
        }

        return $id ?? (string) Str::uuid7();
    }

    /**
     * $write in a transaction of its own; after a rollback, $answer's row (the same submission saved meanwhile), or
     * the open-request refusal for the index, or the error itself.
     *
     * @template TRow of FeeAdjustmentRequest|FeeChargeAdjustment
     *
     * @param  Closure(): TRow  $write
     * @param  Closure(QueryException): (TRow|null)  $answer
     * @return TRow
     */
    private static function requestOnce(Closure $write, Closure $answer): FeeAdjustmentRequest|FeeChargeAdjustment
    {
        try {
            return Transactions::run($write);
        } catch (QueryException $e) {
            return $answer($e) ?? throw (Violation::is($e, 'fee_adjustment_requests_one_open') ? new FieldError('charge', 'fees.adjustment.open_request') : $e);
        }
    }
}
