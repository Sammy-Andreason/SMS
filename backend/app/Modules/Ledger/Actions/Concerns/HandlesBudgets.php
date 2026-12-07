<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions\Concerns;

use App\Modules\Ledger\BudgetStatus;
use App\Modules\Ledger\Models\Budget;
use App\Modules\Ledger\Models\BudgetLine;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Approvals\ApprovalRefused;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Collection;

/**
 * What the budget Actions share (design 3.13, 6.3; plan G3, M8): the budget locked (FOR UPDATE, design 5.5's document
 * step), a submitted budget locked for a decision, its lines rewritten, and the caller's budget brought up to date.
 */
trait HandlesBudgets
{
    /** $budget read again under FOR UPDATE, with its lines. */
    private static function lockBudget(Budget $budget): Budget
    {
        return Budget::query()->with('lines.account')->lockForUpdate()->findOrFail($budget->id);
    }

    /** The caller's $budget as the Action left its locked copy. */
    private static function sync(Budget $budget, Budget $locked): void
    {
        $budget->setRawAttributes($locked->getAttributes(), true);
    }

    /**
     * A submitted budget about to be decided by $userId (design 6.3): locked, refused unless it still waits
     * (`decision|ledger.budget.not_submitted`: a second click, or another approver first), asked of the guard (the
     * permission, never its submitter, D34), and never by any other of its makers either (its author or any editor).
     */
    private static function lockDecidable(ApprovalGuard $guard, Budget $budget, string $userId): Budget
    {
        $locked = self::lockBudget($budget);
        if ($locked->status !== BudgetStatus::Submitted) {
            throw new FieldError('decision', 'ledger.budget.not_submitted');
        }
        $guard->assertMayDecide($locked);
        if (in_array($userId, $locked->makers(), true)) {
            throw new ApprovalRefused(ApprovalRefused::MAKER);
        }

        return $locked;
    }

    /**
     * $budget's lines replaced by $rows (plan M8: the lines are its work in progress; the budget itself is never
     * deleted), and set as its loaded lines.
     *
     * @param  list<array{account_id: string, fiscal_period_id: ?string, amount: Money, is_deduction: bool}>  $rows
     */
    private static function writeLines(Budget $budget, array $rows): Budget
    {
        foreach ($budget->lines()->get() as $old) {
            $old->delete();
        }
        $written = [];
        foreach ($rows as $row) {
            $written[] = BudgetLine::query()->create([...$row, 'budget_id' => $budget->id]);
        }

        return $budget->setRelation('lines', new Collection($written));
    }
}
