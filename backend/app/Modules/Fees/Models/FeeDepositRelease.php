<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\Database\Factories\FeeDepositReleaseFactory;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\RefundMethod;
use App\Modules\People\Models\Student;
use App\Platform\Approvals\Approvable;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalRule;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Database\VoidColumns;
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
 * A release of a student's security deposit (pilot plan B2.4b; spec 4.1): a refund to the family, a part kept for
 * damages and a part used for the student's fees, asked by the accountant (RequestDepositRelease), decided by the
 * principal and never by its maker (ApproveDepositRelease, RejectDepositRelease; D34). On approval the damages part
 * posts (P21) and the fees part becomes a fee payment from the deposit (P22); the refund part posts when it is
 * marked paid (B2.5). Until it is rejected or voided it holds its parts of the deposit, so nothing else takes them.
 * Auditable writes `fees.deposit_release.created` (it is asked), `.approved`, `.rejected`, `.paid` and `.voided`.
 *
 * @property string $id
 * @property string $school_id
 * @property string $student_id
 * @property Money $refund_amount
 * @property Money $damages_amount
 * @property Money $fees_amount
 * @property string $reason
 * @property DepositReleaseStatus $status
 * @property CarbonImmutable $requested_on
 * @property CarbonImmutable|null $entry_date the day P21 and P22 posted
 * @property string|null $fee_payment_id the payment from the deposit its fees part became
 * @property CarbonImmutable|null $paid_on
 * @property CarbonImmutable|null $paid_at
 * @property RefundMethod|null $method
 * @property string|null $paid_from_account_id
 * @property string|null $reference
 * @property string|null $refund_no
 * @property string|null $submitted_by_user_id
 * @property CarbonImmutable|null $submitted_at
 * @property string|null $decided_by_user_id
 * @property CarbonImmutable|null $decided_at
 * @property ApprovalDecision|null $decision
 * @property string|null $decision_reason
 * @property CarbonImmutable|null $voided_at
 * @property string|null $voided_by_user_id
 * @property string|null $void_reason
 * @property-read Student $student
 * @property-read User $maker the user who asked for it
 * @property-read FeePayment|null $payment
 */
#[Fillable(['student_id', 'refund_amount', 'damages_amount', 'fees_amount', 'reason', 'status', 'requested_on'])]
#[Classified(DataClass::Master)]
#[UseFactory(FeeDepositReleaseFactory::class)]
class FeeDepositRelease extends Model implements Approvable
{
    /** @use HasFactory<FeeDepositReleaseFactory> */
    use Auditable, BelongsToSchool, HasFactory, VoidColumns;

    protected $table = 'fee_deposit_releases';

    /** Always approved, by fees.deposit.approve, never by its maker (spec 4.1, D34). */
    public function approvalRule(): ApprovalRule
    {
        return new ApprovalRule(FeesPermission::DEPOSIT_APPROVE);
    }

    public function makerUserId(): ?string
    {
        return $this->submitted_by_user_id;
    }

    /** No threshold: every release waits for the principal. */
    public function approvalAmount(): ?Money
    {
        return null;
    }

    /** The three parts together. */
    public function total(): Money
    {
        return Money::sum([$this->refund_amount, $this->damages_amount, $this->fees_amount]);
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<User, $this> */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    /** @return BelongsTo<FeePayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(FeePayment::class, 'fee_payment_id');
    }

    /** @return array<string, string> */
    protected function auditStatusVerbs(): array
    {
        return [
            DepositReleaseStatus::Approved->value => 'approved',
            DepositReleaseStatus::Rejected->value => 'rejected',
            DepositReleaseStatus::Paid->value => 'paid',
            DepositReleaseStatus::Void->value => 'voided',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'refund_amount' => MoneyCast::class,
            'damages_amount' => MoneyCast::class,
            'fees_amount' => MoneyCast::class,
            'status' => DepositReleaseStatus::class,
            'requested_on' => 'immutable_date',
            'entry_date' => 'immutable_date',
            'paid_on' => 'immutable_date',
            'paid_at' => 'immutable_datetime',
            'method' => RefundMethod::class,
            'submitted_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'decision' => ApprovalDecision::class,
            'voided_at' => 'immutable_datetime',
        ];
    }
}
