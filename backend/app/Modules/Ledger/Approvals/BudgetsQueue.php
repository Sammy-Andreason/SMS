<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Approvals;

use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\Budget;
use App\Modules\Ledger\Queries\BudgetReads;
use App\Platform\Approvals\ModuleQueue;

/**
 * The budgets waiting for the signed-in user's decision, in the approvals inbox (plan M5, E5, G3): what the budget
 * approvals page lists (BudgetReads::waiting, never one they made).
 */
final class BudgetsQueue extends ModuleQueue
{
    public const array MODELS = [Budget::class];

    protected const string KEY = 'ledger.budgets';

    protected const string PERMISSION = LedgerPermission::BUDGET_APPROVE;

    protected const string ROUTE = 'ledger.approvals.budgets';

    public function count(): int
    {
        return BudgetReads::waiting()->count();
    }
}
