<?php

declare(strict_types=1);

namespace App\Modules\Payables\Approvals;

use App\Modules\Payables\BillApprovalTier;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Queries\BillApprovals;
use App\Platform\Approvals\ModuleQueue;

/**
 * The bills above the approval limit waiting for the signed-in user's decision, in the approvals inbox (plan M5, E5):
 * what the bill approvals page lists (BillApprovals::waiting, never one they made). Only the standard tier: a bill above
 * the principal's limit is HighBillsQueue's (pilot plan B1.3), so a user who may decide both counts it once.
 */
final class BillsQueue extends ModuleQueue
{
    public const array MODELS = [Bill::class];

    protected const string KEY = 'payables.bills';

    protected const string PERMISSION = PayablesPermission::BILL_APPROVE;

    protected const string ROUTE = 'payables.approvals';

    public function count(): int
    {
        return BillApprovals::waiting(BillApprovalTier::Standard)->count();
    }
}
