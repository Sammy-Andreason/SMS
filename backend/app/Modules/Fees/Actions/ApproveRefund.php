<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\HandlesRefunds;
use App\Modules\Fees\Models\FeeRefund;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Database\Transactions;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Approves a refund waiting (design 6.3, D25): by a holder of fees.refund.approve who is not its maker, even one
 * holding both roles (D34, ApprovalGuard). Refused unless it still waits (`decision`, `fees.refund.not_submitted`): a
 * second approval does nothing. Nothing posts: the refund posts when it is marked paid (MarkRefundPaid, P10). Its
 * part of the line has been held since it was asked, so there is nothing to work out again. Auditable writes
 * `fees.refund.approved`. Locks: Concerns\HandlesRefunds::lockRefund().
 */
final readonly class ApproveRefund
{
    use HandlesRefunds;

    public function __construct(private CurrentSchool $current, private ApprovalGuard $guard) {}

    public function handle(FeeRefund $refund): FeeRefund
    {
        $this->current->require();

        return Transactions::run(fn (): FeeRefund => self::decide($this->guard, $refund, ApprovalDecision::Approved));
    }
}
