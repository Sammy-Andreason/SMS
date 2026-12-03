<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\ConcessionStatus;
use App\Modules\Fees\Models\FeeConcession;
use App\Platform\Authorization\AccessContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * What waits for a fee decision (plan N5, design 6.3), a plain read for the Fees approvals screen: the documents the
 * current user may decide, which is those submitted, of a type whose approve permission they hold, made by someone
 * else (D34: never their own). There is no registry of approvable types: this query names its own (here concessions;
 * C10a and C10b add cancellations, write-offs and refunds). The Actions ask ApprovalGuard again when one is decided.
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
}
