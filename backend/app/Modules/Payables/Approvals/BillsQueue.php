<?php

declare(strict_types=1);

namespace App\Modules\Payables\Approvals;

use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Queries\BillApprovals;
use App\Platform\Approvals\Contracts\ApprovalQueue;

/** The bills above the approval limit waiting for the signed-in user's decision, in the approvals inbox (plan M5, E5). */
final class BillsQueue implements ApprovalQueue
{
    public const array MODELS = [Bill::class];

    public function key(): string
    {
        return 'payables.bills';
    }

    public function label(): string
    {
        return (string) __('approvals.queue.payables.bills');
    }

    public function permission(): string
    {
        return PayablesPermission::BILL_APPROVE;
    }

    /** What the bill approvals page lists (BillApprovals::waiting: never one this user made). */
    public function count(): int
    {
        return BillApprovals::waiting()->count();
    }

    public function url(): string
    {
        return 'payables.approvals';
    }
}
