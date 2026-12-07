<?php

declare(strict_types=1);

use App\Modules\Ledger\BudgetStatus;
use App\Modules\Ledger\Queries\Schema\BudgetTriggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Budgets (design 3.13, 6.3; D49; plan G3, M8; Master, approvable). A budget is the accountant's plan for one
     * financial year: an amount per income or expense account for the year or by month (budget_lines; Draft). It is
     * written while a `draft` (SaveBudget, CopyBudget), submitted, then approved or rejected by the principal (never by
     * its author, an editor or its submitter: `created_by_user_id`, `updated_by_user_id`, `editor_user_ids`, the
     * approvable columns). `total_amount` is the sum of its lines' amounts (linesSumTo), so the decision covers the money.
     *
     * Each status is held by a CHECK: a draft is neither submitted nor decided; a submitted one waits; an approved or
     * rejected one is decided so. Once submitted it is frozen but for its status and decision (freezeRows from
     * `submitted` on), so the principal decides what was sent; once decided its year and total never change
     * (approvable). An approved budget takes one more change, `superseded_at`, set once when the principal approves a
     * revision in its place; only an approved budget carries it. One approved budget not superseded per year
     * (`budgets_one_approved`).
     *
     * Lines: each on an income or expense account (BudgetTriggers::incomeOrExpense), for the year (no month) or one month
     * of the budget's own year (`same_year`, both ways), with a positive amount and `is_deduction` for a figure that
     * reads below nothing (fee concessions). An account has one yearly line or lines by month, never both
     * (BudgetTriggers::yearlyOrMonthly), each once (`budget_lines_once`, `budget_lines_yearly_once`). Rewritten while the
     * budget is a draft only (BudgetTriggers::linesOfDraft).
     */
    public function up(): void
    {
        Schema::create('budgets', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('fiscal_year_id', 'fiscal_years');
            $table->text('name');
            $table->enum_check('status', BudgetStatus::class);
            $table->money('total_amount', positive: true);
            $table->timestampTz('superseded_at')->nullable();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('updated_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->jsonb('editor_user_ids')->default('[]');
            $table->approvable(decides: ['fiscal_year_id', 'total_amount']);
            // The FKs to the global users table need an index each (check 6); they cannot lead with school_id.
            $table->index('created_by_user_id');
            $table->index('updated_by_user_id');
            $table->index(['school_id', 'status']);

            $table->uniqueWhere('budgets_one_approved', ['school_id', 'fiscal_year_id'], "status = 'approved' and superseded_at is null");
            $table->checkConstraint('name_text', "btrim(name) <> ''");
            $table->checkConstraint('submitted_complete', '(submitted_by_user_id is null) = (submitted_at is null)');
            $table->checkConstraint('status_as_decided', "case status
                when 'draft' then decision is null and submitted_by_user_id is null
                when 'submitted' then decision is null and submitted_by_user_id is not null
                when 'approved' then decision is not distinct from 'approved'
                else decision is not distinct from 'rejected' end");
            $table->checkConstraint('superseded_only_approved', "superseded_at is null or status = 'approved'");

            $table->freezeRows(
                settableOnce: ['superseded_at'],
                changeable: ['status', 'decided_by_user_id', 'decided_at', 'decision', 'decision_reason'],
                when: "old.status <> 'draft'",
            );
        });

        Schema::create('budget_lines', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('budget_id', 'budgets');
            $table->tenantForeign('account_id', 'ledger_accounts');
            $table->tenantForeign('fiscal_period_id', 'fiscal_periods', nullable: true);
            $table->money('amount', positive: true);
            $table->boolean('is_deduction')->default(false);

            $table->unique(['school_id', 'budget_id', 'account_id', 'fiscal_period_id'], 'budget_lines_once');
            $table->uniqueWhere('budget_lines_yearly_once', ['school_id', 'budget_id', 'account_id'], 'fiscal_period_id is null');
            $table->matchingParents('same_year', 'budget_id', 'budgets', 'fiscal_period_id', 'fiscal_periods', ['fiscal_year_id']);
            $table->linesSumTo('budget_id', 'budgets', 'total_amount', ['amount']);
        });

        Schema::table('budgets', function (Blueprint $table) {
            $table->matchingChildren('lines_same_year', 'budget_lines', 'budget_id', 'fiscal_period_id', 'fiscal_periods', ['fiscal_year_id']);
        });

        BudgetTriggers::linesOfDraft();
        BudgetTriggers::editorsGuard();
        BudgetTriggers::yearlyOrMonthly();
        BudgetTriggers::incomeOrExpense();
    }

    public function down(): void
    {
        Schema::table('budgets', function (Blueprint $table) {
            $table->dropMatchingChildren('lines_same_year');
        });
        Schema::table('budget_lines', function (Blueprint $table) {
            $table->dropLinesSumTo('budgets');
        });
        Schema::dropIfExists('budget_lines');
        Schema::dropIfExists('budgets');
    }
};
