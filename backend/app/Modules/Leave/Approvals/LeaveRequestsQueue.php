<?php

declare(strict_types=1);

namespace App\Modules\Leave\Approvals;

use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Queries\LeaveApprovalsQuery;
use App\Platform\Approvals\ModuleQueue;
use App\Platform\Authorization\AccessContext;

/**
 * The leave requests waiting for the signed-in user's decision, in the approvals inbox (plan L5, N11): what the leave
 * requests page lists (LeaveApprovalsQuery::waiting, never their own).
 */
final class LeaveRequestsQueue extends ModuleQueue
{
    public const array MODELS = [LeaveRequest::class];

    protected const string KEY = 'leave.requests';

    protected const string PERMISSION = LeavePermission::REQUEST_DECIDE;

    protected const string ROUTE = 'leave.approvals';

    public function count(): int
    {
        $access = AccessContext::current();

        return $access === null ? 0 : LeaveApprovalsQuery::waiting($access)->count();
    }
}
