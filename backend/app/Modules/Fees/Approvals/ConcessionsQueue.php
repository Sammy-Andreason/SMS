<?php

declare(strict_types=1);

namespace App\Modules\Fees\Approvals;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Queries\FeeApprovals;
use App\Platform\Approvals\Contracts\ApprovalQueue;

/**
 * The concessions waiting for the signed-in user's decision, in the approvals inbox (plan M5, E5): what the Fees
 * approvals tab lists (FeeApprovals::concessions, never their own).
 */
final class ConcessionsQueue implements ApprovalQueue
{
    public const array MODELS = [FeeConcession::class];

    public function key(): string
    {
        return 'fees.concessions';
    }

    public function label(): string
    {
        return (string) __('approvals.queue.fees.concessions');
    }

    public function permission(): string
    {
        return FeesPermission::CONCESSION_APPROVE;
    }

    public function count(): int
    {
        return FeeApprovals::concessions()->count();
    }

    public function url(): string
    {
        return 'fees.approvals';
    }
}
