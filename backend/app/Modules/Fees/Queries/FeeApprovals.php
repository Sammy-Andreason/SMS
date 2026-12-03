<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\ConcessionStatus;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\RefundStatus;
use App\Platform\Authorization\AccessContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * What waits for a fee decision (plan N5, design 6.3), a plain read for the Fees approvals screen: the documents the
 * current user may decide, which is those submitted, of a type whose approve permission they hold, made by someone
 * else (D34: never their own). There is no registry of approvable types: this query names its own (concessions, and
 * C10a's requests to cancel or write off a charge, C10b's refunds). The Actions ask ApprovalGuard again when one is decided.
 */
final class FeeApprovals
{
    /**
     * The concessions waiting that the current user may decide, with their student, type and head loaded; none
     * without fees.concession.approve.
     *
     * @return Builder<FeeConcession>
     */
    public static function concessions(): Builder
    {
        $query = FeeConcession::query()->where('fee_concessions.status', ConcessionStatus::Submitted)
            ->with(['feeEnrolment.enrolment.student', 'type', 'head', 'maker']);
        $access = AccessContext::current();
        $permission = (new FeeConcession)->approvalRule()->permission;

        if ($access === null || ! AccessContext::currentCan($permission)) {
            return $query->whereKey([]);
        }

        return $query->where('fee_concessions.submitted_by_user_id', '!=', $access->userId);
    }

    /**
     * The requests to cancel or write off a charge waiting that the current user may decide: of each kind whose
     * approve permission they hold (fees.cancellation.approve, fees.writeoff.approve), never their own; with the
     * charge, its student and head, and the maker loaded. None without either permission.
     *
     * @return Builder<FeeAdjustmentRequest>
     */
    public static function adjustmentRequests(): Builder
    {
        $query = FeeAdjustmentRequest::query()->where('fee_adjustment_requests.status', AdjustmentRequestStatus::Submitted)
            ->with(['charge.enrolment.student', 'charge.head', 'maker']);
        $access = AccessContext::current();
        $kinds = array_values(array_filter(
            AdjustmentKind::requestable(),
            fn (AdjustmentKind $kind): bool => AccessContext::currentCan($kind->approvePermission()),
        ));

        if ($access === null || $kinds === []) {
            return $query->whereKey([]);
        }

        return $query->whereIn('fee_adjustment_requests.kind', $kinds)->where('fee_adjustment_requests.submitted_by_user_id', '!=', $access->userId);
    }

    /**
     * The refunds waiting that the current user may decide (C10b): with fees.refund.approve, never their own; with
     * the student, the payment and the maker loaded. None without it.
     *
     * @return Builder<FeeRefund>
     */
    public static function refunds(): Builder
    {
        $query = FeeRefund::query()->where('fee_refunds.status', RefundStatus::Submitted)->with(['student', 'line.payment', 'maker']);
        $access = AccessContext::current();

        if ($access === null || ! AccessContext::currentCan((new FeeRefund)->approvalRule()->permission)) {
            return $query->whereKey([]);
        }

        return $query->where('fee_refunds.submitted_by_user_id', '!=', $access->userId);
    }
}
