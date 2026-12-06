<?php

declare(strict_types=1);

namespace App\Modules\Fees\Approvals;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Queries\FeeApprovals;
use App\Platform\Approvals\Contracts\ApprovalQueue;

/**
 * The refunds waiting for the signed-in user's decision, in the approvals inbox (plan M5, E5): what the Fees approvals
 * tab lists (FeeApprovals::refunds, never their own).
 */
final class RefundsQueue implements ApprovalQueue
{
    public const array MODELS = [FeeRefund::class];

    public function key(): string
    {
        return 'fees.refunds';
    }

    public function label(): string
    {
        return (string) __('approvals.queue.fees.refunds');
    }

    public function permission(): string
    {
        return FeesPermission::REFUND_APPROVE;
    }

    public function count(): int
    {
        return FeeApprovals::refunds()->count();
    }

    public function url(): string
    {
        return 'fees.approvals.refunds';
    }
}
