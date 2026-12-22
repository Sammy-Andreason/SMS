<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\ConcessionStatus;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\RefundStatus;
use App\Platform\Authorization\AccessContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * What waits for a fee decision (plan N5, design 6.3), a plain read for the Fees approvals screen: the documents the
 * current user may decide, which is those submitted, of a type whose approve permission they hold, made by someone
 * else (D34: never their own). There is no registry of approvable types: this query names its own (concessions, and
 * C10a's requests to cancel or write off a charge, C10b's refunds, pilot plan B2.4b's deposit releases). The Actions ask ApprovalGuard again when one is decided.
 */
final class FeeApprovals
{
    /**
     * The concessions waiting that the current user may decide; none without fees.concession.approve. A bare builder
     * (the approvals inbox counts it; the tab loads what it shows).
     *
     * @return Builder<FeeConcession>
     */
    public static function concessions(): Builder
    {
        return self::waiting(FeeConcession::query()->where('fee_concessions.status', ConcessionStatus::Submitted), (new FeeConcession)->approvalRule()->permission, 'fee_concessions');
    }

    /**
     * The requests to cancel or write off a charge waiting that the current user may decide: of each kind whose
     * approve permission they hold (fees.cancellation.approve, fees.writeoff.approve), never their own. None without
     * either permission. A bare builder, as concessions().
     *
     * @return Builder<FeeAdjustmentRequest>
     */
    public static function adjustmentRequests(): Builder
    {
        $query = FeeAdjustmentRequest::query()->where('fee_adjustment_requests.status', AdjustmentRequestStatus::Submitted);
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
     * The refunds waiting that the current user may decide (C10b): with fees.refund.approve, never their own. None
     * without it. A bare builder, as concessions().
     *
     * @return Builder<FeeRefund>
     */
    public static function refunds(): Builder
    {
        return self::waiting(FeeRefund::query()->where('fee_refunds.status', RefundStatus::Submitted), (new FeeRefund)->approvalRule()->permission, 'fee_refunds');
    }

    /**
     * The releases of security deposits waiting that the current user may decide (pilot plan B2.4b): with
     * fees.deposit.approve, never their own. None without it. A bare builder, as concessions().
     *
     * @return Builder<FeeDepositRelease>
     */
    public static function depositReleases(): Builder
    {
        return self::waiting(FeeDepositRelease::query()->where('fee_deposit_releases.status', DepositReleaseStatus::Requested), (new FeeDepositRelease)->approvalRule()->permission, 'fee_deposit_releases');
    }

    /**
     * $query (a document's waiting rows, in $table) as the current user may decide them: none without $permission,
     * never their own.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private static function waiting(Builder $query, string $permission, string $table): Builder
    {
        $access = AccessContext::current();
        if ($access === null || ! AccessContext::currentCan($permission)) {
            return $query->whereKey([]);
        }

        return $query->where("{$table}.submitted_by_user_id", '!=', $access->userId);
    }
}
