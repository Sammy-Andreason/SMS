<?php

declare(strict_types=1);

namespace App\Modules\Fees\Approvals;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Queries\FeeApprovals;
use App\Platform\Approvals\Contracts\ApprovalQueue;

/**
 * The requests to cancel or write off a charge waiting for the signed-in user's decision, in the approvals inbox (plan
 * M5, E5): what the Fees approvals tab lists (FeeApprovals::adjustmentRequests: of a kind they may decide, never their
 * own). Its permission is the tab route's, fees.cancellation.approve, which a guard rail holds is granted with
 * fees.writeoff.approve (FeesPermission::APPROVE).
 */
final class AdjustmentsQueue implements ApprovalQueue
{
    public const array MODELS = [FeeAdjustmentRequest::class];

    public function key(): string
    {
        return 'fees.adjustments';
    }

    public function label(): string
    {
        return (string) __('approvals.queue.fees.adjustments');
    }

    public function permission(): string
    {
        return FeesPermission::CANCELLATION_APPROVE;
    }

    public function count(): int
    {
        return FeeApprovals::adjustmentRequests()->count();
    }

    public function url(): string
    {
        return 'fees.approvals.adjustments';
    }
}
