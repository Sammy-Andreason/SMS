<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Actions\Concerns\HandlesBudgets;
use App\Modules\Ledger\BudgetStatus;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\Budget;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Submits a draft budget for the principal's decision (design 3.13, 6.3; D49; plan G3): every budget waits for it.
 * Refused unless it is still a draft (`form|ledger.budget.not_a_draft`), and with a line on an account that no longer
 * takes postings (archived or made a group since it was saved: `lines|ledger.budget.account_not_postable`), so the
 * principal never approves a budget the reports cannot show. Its submitter is the signed-in user; from here on it is
 * held as sent (the freeze). Auditable writes `ledger.budget.submitted`. ledger.budget.manage. Locks: the budget FOR
 * UPDATE.
 */
final readonly class SubmitBudget
{
    use HandlesBudgets;

    public function __construct(private CurrentSchool $current) {}

    public function handle(Budget $budget): Budget
    {
        $userId = AccessContext::require(LedgerPermission::BUDGET_MANAGE)->userId;
        $this->current->require();

        return Transactions::run(function () use ($budget, $userId): Budget {
            $locked = self::lockBudget($budget);
            if (! $locked->status->isEditable()) {
                throw new FieldError('form', 'ledger.budget.not_a_draft');
            }
            foreach ($locked->lines as $line) {
                if (! $line->account->takesPostings()) {
                    throw new FieldError('lines', 'ledger.budget.account_not_postable');
                }
            }

            $locked->forceFill(['status' => BudgetStatus::Submitted, 'submitted_by_user_id' => $userId, 'submitted_at' => now()])->save();
            self::sync($budget, $locked);

            return $locked;
        });
    }
}
