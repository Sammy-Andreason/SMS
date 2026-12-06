<?php

declare(strict_types=1);

namespace App\Modules\Fees\Approvals;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Queries\FeeApprovals;
use App\Platform\Approvals\ModuleQueue;

/**
 * The requests to cancel or write off a charge waiting for the signed-in user's decision, in the approvals inbox (plan
 * M5, E5): what the Fees approvals tab lists (FeeApprovals::adjustmentRequests: of a kind they may decide, never their
 * own). Its permission is the tab route's, fees.cancellation.approve, which a guard rail holds is granted with
 * fees.writeoff.approve (FeesPermission::APPROVE).
 */
final class AdjustmentsQueue extends ModuleQueue
{
    public const array MODELS = [FeeAdjustmentRequest::class];

    protected const string KEY = 'fees.adjustments';

    protected const string PERMISSION = FeesPermission::CANCELLATION_APPROVE;

    protected const string ROUTE = 'fees.approvals.adjustments';

    public function count(): int
    {
        return FeeApprovals::adjustmentRequests()->count();
    }
}
