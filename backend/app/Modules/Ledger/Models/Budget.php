<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\BudgetStatus;
use App\Modules\Ledger\Database\Factories\BudgetFactory;
use App\Modules\Ledger\LedgerPermission;
use App\Platform\Approvals\Approvable;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalRule;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Money\MoneyCast;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A financial year's budget (design 3.13, 6.3; D49; plan G3, M8): an amount per income or expense account for the year
 * or by month, written by the accountant (SaveBudget, CopyBudget), submitted (SubmitBudget) and approved or rejected by
 * the principal (ApproveBudget, RejectBudget; never by its author, any editor or its submitter). One approved budget is
 * in force a year (`budgets_one_approved`); a revision approved in its place stamps the old one `superseded_at`.
 * Auditable writes `ledger.budget.created`, `.updated`, `.submitted`, `.approved` and `.rejected`; the one a revision
 * replaces gets `.updated` with `superseded_at` and the reason naming the revision.
 *
 * @property string $id
 * @property string $school_id
 * @property string $fiscal_year_id
 * @property string $name
 * @property BudgetStatus $status
 * @property Money $total_amount the sum of its lines' amounts (each line's size, a deduction's included)
 * @property CarbonImmutable|null $superseded_at when a revision was approved in its place
 * @property string|null $created_by_user_id
 * @property string|null $updated_by_user_id
 * @property list<string> $editor_user_ids every user who saved it, in the order they first did
 * @property string|null $submitted_by_user_id
 * @property CarbonImmutable|null $submitted_at
 * @property string|null $decided_by_user_id
 * @property CarbonImmutable|null $decided_at
 * @property ApprovalDecision|null $decision
 * @property string|null $decision_reason
 * @property-read FiscalYear $fiscalYear
 * @property-read Collection<int, BudgetLine> $lines
 * @property-read User|null $maker the user who submitted it
 */
#[Fillable(['fiscal_year_id', 'name', 'total_amount', 'status'])]
#[Classified(DataClass::Master)]
#[UseFactory(BudgetFactory::class)]
class Budget extends Model implements Approvable
{
    /** @use HasFactory<BudgetFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'budgets';

    /** A new budget has no editors yet, as the column's default says. */
    protected $attributes = ['editor_user_ids' => '[]'];

    /** Always decided by a holder of ledger.budget.approve, never by its maker (design 6.3, D34); no threshold. */
    public function approvalRule(): ApprovalRule
    {
        return new ApprovalRule(LedgerPermission::BUDGET_APPROVE);
    }

    public function makerUserId(): ?string
    {
        return $this->submitted_by_user_id;
    }

    /** No threshold: every budget waits for the principal. */
    public function approvalAmount(): ?Money
    {
        return null;
    }

    /**
     * Who counts as its maker, so never decides it (D34; the ruling on makers, as journal drafts and bills): its author,
     * every user who ever saved it, its last editor and its submitter. A copy starts with those of the budget it copies.
     * The scope awaitingDecisionBy() says the same in SQL: the two change together.
     *
     * @return list<string>
     */
    public function makers(): array
    {
        return array_values(array_unique(array_filter([$this->created_by_user_id, ...$this->editor_user_ids, $this->updated_by_user_id, $this->submitted_by_user_id], is_string(...))));
    }

    /** Its status as a screen shows it: `superseded` once a revision replaced it, else its status. */
    public function displayStatus(): string
    {
        return $this->superseded_at !== null ? 'superseded' : $this->status->value;
    }

    /** Whether it is the year's budget in force: approved, and not replaced by a revision. */
    public function inForce(): bool
    {
        return $this->status === BudgetStatus::Approved && $this->superseded_at === null;
    }

    /**
     * The budgets waiting for $userId's decision: submitted, and never one they made, as makers() counts them. The one
     * query for the approvals screen and the approvals inbox (BudgetReads::waiting). Whether $userId may decide at all
     * (ledger.budget.approve) is the caller's to ask.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function awaitingDecisionBy(Builder $query, string $userId): void
    {
        $query->where('budgets.status', BudgetStatus::Submitted)
            ->where('budgets.submitted_by_user_id', '!=', $userId)
            ->where(fn (Builder $mine) => $mine->whereNull('budgets.created_by_user_id')->orWhere('budgets.created_by_user_id', '!=', $userId))
            ->where(fn (Builder $mine) => $mine->whereNull('budgets.updated_by_user_id')->orWhere('budgets.updated_by_user_id', '!=', $userId))
            ->whereJsonDoesntContain('budgets.editor_user_ids', $userId);
    }

    /** @return BelongsTo<FiscalYear, $this> */
    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    /** @return HasMany<BudgetLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BudgetLine::class);
    }

    /** @return BelongsTo<User, $this> */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    /** @return array<string, string> */
    protected function auditStatusVerbs(): array
    {
        return [
            BudgetStatus::Submitted->value => 'submitted',
            BudgetStatus::Approved->value => 'approved',
            BudgetStatus::Rejected->value => 'rejected',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => BudgetStatus::class,
            'total_amount' => MoneyCast::class,
            'editor_user_ids' => 'array',
            'superseded_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'decision' => ApprovalDecision::class,
        ];
    }
}
