<?php

declare(strict_types=1);

namespace App\Modules\Leave\Queries;

use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\Models\LeaveRequest;
use App\Platform\Authorization\AccessContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * The leave requests a decider sees (plan L5): the one definition of "for me to decide, never mine" that the requests
 * page lists, the approvals inbox counts (LeaveRequestsQueue) and part 3's contract answers (LeaveApprovals). Never
 * mine: neither one they submitted (ApprovalGuard's maker) nor one of their own staff record's (T27); a request with
 * no maker is nobody's to decide. Nothing at all without leave.request.decide.
 */
final class LeaveApprovalsQuery
{
    /**
     * The waiting requests $access may decide, the oldest first day first: of staff members not archived (review minor
     * 11; restored, theirs wait again).
     *
     * @return Builder<LeaveRequest>
     */
    public static function waiting(AccessContext $access): Builder
    {
        return self::notMine($access)->where('status', LeaveRequestStatus::Waiting)
            ->whereHas('staff', fn (Builder $staff): Builder => $staff->whereNull('archived_at'))
            ->orderBy('from_date')->orderBy('id');
    }

    /**
     * The decided requests (approved or rejected) of others, the newest decision first.
     *
     * @return Builder<LeaveRequest>
     */
    public static function decided(AccessContext $access): Builder
    {
        return self::notMine($access)->whereIn('status', [LeaveRequestStatus::Approved, LeaveRequestStatus::Rejected])
            ->orderByDesc('decided_at')->orderByDesc('id');
    }

    /** @return Builder<LeaveRequest> */
    private static function notMine(AccessContext $access): Builder
    {
        if (! $access->can(LeavePermission::REQUEST_DECIDE)) {
            return LeaveRequest::query()->whereKey([]);
        }

        $query = LeaveRequest::query()->whereNotNull('submitted_by_user_id')->where('submitted_by_user_id', '!=', $access->userId);
        if ($access->staffId !== null) {
            $query->where('staff_id', '!=', $access->staffId);
        }

        return $query;
    }
}
