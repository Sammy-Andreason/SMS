<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Actions\Concerns\HandlesBudgets;
use App\Modules\Ledger\BudgetStatus;
use App\Modules\Ledger\Models\Budget;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Rejects a submitted budget with a reason (design 3.13, 6.3; plan G3, M8): by a holder of ledger.budget.approve who is
 * none of its makers (ApprovalGuard, D34). Refused without a reason (`reason|ledger.budget.decision_reason_required`)
 * and unless it still waits (`decision|ledger.budget.not_submitted`). A rejected budget is final: it is corrected by a
 * copy (CopyBudget). The budget in force, if any, stays. Auditable writes `ledger.budget.rejected` with the reason.
 * Locks: the budget FOR UPDATE.
 */
final readonly class RejectBudget
{
    use HandlesBudgets;

    public function __construct(private CurrentSchool $current, private ApprovalGuard $guard) {}

    public function handle(Budget $budget, ?string $reason): Budget
    {
        $userId = AccessContext::requireUser()->userId;
        $this->current->require();
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'ledger.budget.decision_reason_required'), FieldInput::MAX_LONG_TEXT);

        return Transactions::run(function () use ($budget, $userId, $reason): Budget {
            $locked = self::lockDecidable($this->guard, $budget, $userId);
            $locked->forceFill([
                'status' => BudgetStatus::Rejected,
                'decided_by_user_id' => $userId,
                'decided_at' => now(),
                'decision' => ApprovalDecision::Rejected,
                'decision_reason' => $reason,
            ])->withAuditReason($reason)->save();
            self::sync($budget, $locked);

            return $locked;
        });
    }
}
