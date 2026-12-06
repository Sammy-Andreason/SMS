<?php

declare(strict_types=1);

namespace App\Modules\Fees\Approvals;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Queries\FeeApprovals;
use App\Platform\Approvals\ModuleQueue;

/**
 * The refunds waiting for the signed-in user's decision, in the approvals inbox (plan M5, E5): what the Fees approvals
 * tab lists (FeeApprovals::refunds, never their own).
 */
final class RefundsQueue extends ModuleQueue
{
    public const array MODELS = [FeeRefund::class];

    protected const string KEY = 'fees.refunds';

    protected const string PERMISSION = FeesPermission::REFUND_APPROVE;

    protected const string ROUTE = 'fees.approvals.refunds';

    public function count(): int
    {
        return FeeApprovals::refunds()->count();
    }
}
