<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Payables\Actions\Concerns\DecidesBills;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Rejects a bill waiting above the school's limit, with a reason (design 6.3; plan E2a, M8): by a holder of its
 * tier's permission (payables.bill.approve, or payables.bill.approve_high for a high bill: pilot plan B1.1) who is none
 * of its makers (ApprovalGuard, D34; the ruling on makers). Refused without a reason
 * (`reason|payables.bill.decision_reason_required`) and unless it still waits (`decision|payables.bill.not_submitted`).
 * A rejected bill is final: it is corrected by a copy (CopyBill). Nothing posts. Auditable writes
 * `payables.bill.rejected` with the reason. Locks: the supplier FOR UPDATE, the bill FOR UPDATE.
 */
final readonly class RejectBill
{
    use DecidesBills;

    public function __construct(private CurrentSchool $current, private ApprovalGuard $guard) {}

    public function handle(Bill $bill, ?string $reason): Bill
    {
        $userId = AccessContext::requireUser()->userId;
        $this->current->require();
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'payables.bill.decision_reason_required'), FieldInput::MAX_LONG_TEXT);

        return Transactions::run(function () use ($bill, $userId, $reason): Bill {
            $locked = self::lockDecidable($this->guard, $bill, $userId);
            $locked->forceFill([
                'status' => BillStatus::Rejected,
                'decided_by_user_id' => $userId,
                'decided_at' => now(),
                'decision' => ApprovalDecision::Rejected,
                'decision_reason' => $reason,
            ])->withAuditReason($reason)->save();
            self::sync($bill, $locked);

            return $locked;
        });
    }
}
