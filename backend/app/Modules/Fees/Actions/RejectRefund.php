<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\HandlesRefunds;
use App\Modules\Fees\Models\FeeRefund;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Rejects a refund waiting, with a reason (design 6.3): by a holder of fees.refund.approve who is not its maker (D34,
 * ApprovalGuard). Refused unless it still waits (`decision`, `fees.refund.not_submitted`). The part of the line it
 * held is free again (for charges, or another refund). Auditable writes `fees.refund.rejected` with the reason.
 * Locks: Concerns\HandlesRefunds::lockRefund().
 */
final readonly class RejectRefund
{
    use HandlesRefunds;

    public function __construct(private CurrentSchool $current, private ApprovalGuard $guard) {}

    public function handle(FeeRefund $refund, ?string $reason): FeeRefund
    {
        $this->current->require();
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'fees.refund.decision_reason_required'));

        return Transactions::run(fn (): FeeRefund => self::decide($this->guard, $refund, ApprovalDecision::Rejected, $reason));
    }
}
