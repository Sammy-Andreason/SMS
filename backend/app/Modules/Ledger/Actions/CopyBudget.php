<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Actions\Concerns\HandlesBudgets;
use App\Modules\Ledger\BudgetStatus;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\Budget;
use App\Modules\Ledger\Models\BudgetLine;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Copies a decided budget to a new draft (plan G3, M8): a rejected one, which is final, to correct it; an approved one,
 * which is frozen, to revise it (the principal then approves the revision in its place: ApproveBudget). Its year, name
 * and lines, its author the signed-in user. Its lines are still whose they were: the copy's editors start as the
 * source's makers and the copier, so none of them decides the copy either. Only a rejected or an approved budget is
 * copied (`form|ledger.budget.copy_decided_only`), read again here (it is frozen, so it needs no lock).
 * ledger.budget.manage.
 */
final readonly class CopyBudget
{
    use HandlesBudgets;

    public function __construct(private CurrentSchool $current) {}

    public function handle(Budget $source): Budget
    {
        $userId = AccessContext::require(LedgerPermission::BUDGET_MANAGE)->userId;
        $this->current->require();

        return Transactions::run(function () use ($source, $userId): Budget {
            $source = Budget::query()->findOrFail($source->id);
            if (! $source->status->isCopyable()) {
                throw new FieldError('form', 'ledger.budget.copy_decided_only');
            }

            $copy = new Budget([
                'fiscal_year_id' => $source->fiscal_year_id,
                'name' => $source->name,
                'total_amount' => $source->total_amount,
                'status' => BudgetStatus::Draft,
            ]);
            $copy->forceFill(['created_by_user_id' => $userId, 'updated_by_user_id' => $userId, 'editor_user_ids' => array_values(array_unique([...$source->makers(), $userId]))])->save();

            return self::writeLines($copy, array_values($source->lines()->get()->map(fn (BudgetLine $line): array => [
                'account_id' => $line->account_id,
                'fiscal_period_id' => $line->fiscal_period_id,
                'amount' => $line->amount,
                'is_deduction' => $line->is_deduction,
            ])->all()));
        });
    }
}
