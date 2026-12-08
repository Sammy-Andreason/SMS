<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Actions\Concerns\HandlesBudgets;
use App\Modules\Ledger\BudgetStatus;
use App\Modules\Ledger\Models\Budget;
use App\Modules\Ledger\Queries\BudgetReads;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Approves a submitted budget (design 3.13, 6.3; D49; plan G3): by a holder of ledger.budget.approve who is none of its
 * makers (its author, an editor or its submitter), even one holding both roles (ApprovalGuard, D34). Refused unless it
 * still waits (`decision|ledger.budget.not_submitted`), and with a line on an account that no longer takes postings
 * (`lines|ledger.budget.account_not_postable`, as at submit).
 *
 * One budget is in force a year. While its year has one, the approval is refused (`form|ledger.budget.already_approved`)
 * unless the principal approves it in that one's place ($replace): a revision. The one in force is frozen, so it only
 * gains `superseded_at` (Auditable writes `ledger.budget.updated` with the revision named as the reason), before this
 * one is approved, which the unique index `budgets_one_approved` checks at once. With $replace and nothing in force it
 * is simply approved. Auditable writes `ledger.budget.approved`. Nothing posts.
 *
 * Locks: the budget FOR UPDATE, then its year's approvals lock (BudgetReads::lockYear: two approvals for one year go
 * one after the other), then the budget in force FOR UPDATE.
 */
final readonly class ApproveBudget
{
    use HandlesBudgets;

    public function __construct(private CurrentSchool $current, private ApprovalGuard $guard) {}

    public function handle(Budget $budget, bool $replace = false): Budget
    {
        $userId = AccessContext::requireUser()->userId;
        $this->current->require();

        return Transactions::run(function () use ($budget, $replace, $userId): Budget {
            $locked = self::lockDecidable($this->guard, $budget, $userId);
            // An account archived or made a group since the submit (G3 review M-5): never approve what the reports
            // cannot show, as SubmitBudget refuses it.
            foreach ($locked->lines as $line) {
                if (! $line->account->takesPostings()) {
                    throw new FieldError('lines', 'ledger.budget.account_not_postable');
                }
            }
            BudgetReads::lockYear($locked->fiscal_year_id);

            $inForce = Budget::query()->where('fiscal_year_id', $locked->fiscal_year_id)->where('status', BudgetStatus::Approved)
                ->whereNull('superseded_at')->lockForUpdate()->first();
            if ($inForce !== null) {
                if (! $replace) {
                    throw new FieldError('form', 'ledger.budget.already_approved');
                }
                $inForce->forceFill(['superseded_at' => now()])->withAuditReason((string) __('ledger.budget.superseded_by', ['name' => $locked->name]))->save();
            }

            $locked->forceFill([
                'status' => BudgetStatus::Approved,
                'decided_by_user_id' => $userId,
                'decided_at' => now(),
                'decision' => ApprovalDecision::Approved,
            ])->save();
            self::sync($budget, $locked);

            return $locked;
        });
    }
}
