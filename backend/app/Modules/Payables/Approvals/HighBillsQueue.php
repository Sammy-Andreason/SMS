<?php

declare(strict_types=1);

namespace App\Modules\Payables\Approvals;

use App\Modules\Payables\BillApprovalTier;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Queries\BillApprovals;
use App\Platform\Approvals\ModuleQueue;

/**
 * The bills above the principal's limit waiting for the signed-in user's decision, in the approvals inbox (pilot plan
 * B1.3; spec 3.4): what the director's approvals page lists (BillApprovals::waiting of the high tier, never one they
 * made). Bill is the one model split between two queues by its tier; BillsQueue counts the standard ones, so a user
 * who may decide both counts each bill once.
 */
final class HighBillsQueue extends ModuleQueue
{
    public const array MODELS = [Bill::class];

    protected const string KEY = 'payables.bills_high';

    protected const string PERMISSION = PayablesPermission::BILL_APPROVE_HIGH;

    protected const string ROUTE = 'payables.approvals.high';

    public function count(): int
    {
        return BillApprovals::waiting(BillApprovalTier::High)->count();
    }
}
