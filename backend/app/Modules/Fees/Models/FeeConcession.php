<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\ConcessionMethod;
use App\Modules\Fees\ConcessionStatus;
use App\Modules\Fees\Database\Factories\FeeConcessionFactory;
use App\Modules\Fees\FeesPermission;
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
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A concession on one head of a student's fees (design 3.5, D11): of a type, a percent of each charge or a fixed
 * amount per month, from a month and, once ended, to a month (firsts of months, `to_month` included). Proposed by
 * the accountant (ProposeConcession, which submits it), approved or rejected by the principal, never its maker
 * (ApproveConcession, RejectConcession; D34), and ended from a month (EndConcession). An approved concession reduces
 * each charge of its head made after the approval whose first month it is in force for (dues generation writes the
 * adjustment, D13); it never changes a charge already issued. Auditable writes `fees.concession.created`, and
 * `.approved`, `.rejected` and `.ended` as its status moves.
 *
 * @property string $id
 * @property string $school_id
 * @property string $fee_enrolment_id
 * @property string $fee_concession_type_id
 * @property string $fee_head_id
 * @property ConcessionMethod $method
 * @property string|null $rate a decimal from 0 to 1, as numeric(9,6) gives it
 * @property Money|null $amount
 * @property CarbonImmutable $from_month
 * @property CarbonImmutable|null $to_month
 * @property string $reason
 * @property ConcessionStatus $status
 * @property string|null $submitted_by_user_id
 * @property CarbonImmutable|null $submitted_at
 * @property string|null $decided_by_user_id
 * @property CarbonImmutable|null $decided_at
 * @property ApprovalDecision|null $decision
 * @property string|null $decision_reason
 * @property-read FeeEnrolment $feeEnrolment
 * @property-read FeeConcessionType $type
 * @property-read FeeHead $head
 * @property-read User $maker the user who submitted it
 */
#[Fillable(['fee_enrolment_id', 'fee_concession_type_id', 'fee_head_id', 'method', 'rate', 'amount', 'from_month', 'to_month', 'reason', 'status'])]
#[Classified(DataClass::Master)]
#[UseFactory(FeeConcessionFactory::class)]
class FeeConcession extends Model implements Approvable
{
    /** @use HasFactory<FeeConcessionFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'fee_concessions';

    /** Always approved, by fees.concession.approve, never by its maker (design 6.3, D11, D34). */
    public function approvalRule(): ApprovalRule
    {
        return new ApprovalRule(FeesPermission::CONCESSION_APPROVE);
    }

    public function makerUserId(): ?string
    {
        return $this->submitted_by_user_id;
    }

    /** No threshold: every concession waits for the principal. */
    public function approvalAmount(): ?Money
    {
        return null;
    }

    /** @return BelongsTo<FeeEnrolment, $this> */
    public function feeEnrolment(): BelongsTo
    {
        return $this->belongsTo(FeeEnrolment::class);
    }

    /** @return BelongsTo<FeeConcessionType, $this> */
    public function type(): BelongsTo
    {
        return $this->belongsTo(FeeConcessionType::class, 'fee_concession_type_id');
    }

    /** @return BelongsTo<FeeHead, $this> */
    public function head(): BelongsTo
    {
        return $this->belongsTo(FeeHead::class, 'fee_head_id');
    }

    /** @return BelongsTo<User, $this> */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    /** Whether a charge carries it: an adjustment names it (reversed or not, it did apply). */
    public function hasBeenApplied(): bool
    {
        return FeeChargeAdjustment::query()->where('fee_concession_id', $this->id)->exists();
    }

    /** @return array<string, string> */
    protected function auditStatusVerbs(): array
    {
        return [
            ConcessionStatus::Approved->value => 'approved',
            ConcessionStatus::Rejected->value => 'rejected',
            ConcessionStatus::Ended->value => 'ended',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'method' => ConcessionMethod::class,
            'rate' => 'decimal:6',
            'amount' => MoneyCast::class,
            'from_month' => 'immutable_date',
            'to_month' => 'immutable_date',
            'status' => ConcessionStatus::class,
            'submitted_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'decision' => ApprovalDecision::class,
        ];
    }
}
