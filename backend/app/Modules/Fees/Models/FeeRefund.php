<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\Database\Factories\FeeRefundFactory;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\RefundMethod;
use App\Modules\Fees\RefundStatus;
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
 * A refund of money held in advance (design 3.6, 6.3; D25; plan N4): of one payment line's advance, to its student,
 * asked by the accountant (RequestRefund), decided by the principal and never by its maker (ApproveRefund,
 * RejectRefund; D34), then marked paid (MarkRefundPaid: its voucher number and P10), or voided (VoidRefund: a paid
 * one's journal reversed). Until it is rejected or voided it holds its part of the line, so nothing else uses it.
 * Auditable writes the design's events (6.4): `fees.refund.created`, `.approved`, `.rejected`, `.paid` and `.voided`.
 *
 * @property string $id
 * @property string $school_id
 * @property string $student_id
 * @property string $fee_payment_line_id
 * @property Money $amount
 * @property RefundMethod|null $method chosen when it is paid
 * @property string|null $paid_from_account_id
 * @property string|null $reference a transfer's journal number or a cheque's number; none for cash
 * @property string|null $voucher_no
 * @property CarbonImmutable|null $paid_on
 * @property string $reason
 * @property RefundStatus $status
 * @property string|null $submitted_by_user_id
 * @property CarbonImmutable|null $submitted_at
 * @property string|null $decided_by_user_id
 * @property CarbonImmutable|null $decided_at
 * @property ApprovalDecision|null $decision
 * @property string|null $decision_reason
 * @property CarbonImmutable|null $voided_at
 * @property string|null $voided_by_user_id
 * @property string|null $void_reason
 * @property-read FeePaymentLine $line
 * @property-read Student $student
 * @property-read User $maker the user who asked for it
 */
#[Fillable(['student_id', 'fee_payment_line_id', 'amount', 'reason', 'status'])]
#[Classified(DataClass::Master)]
#[UseFactory(FeeRefundFactory::class)]
class FeeRefund extends Model implements Approvable
{
    /** @use HasFactory<FeeRefundFactory> */
    use Auditable, BelongsToSchool, HasFactory, VoidColumns;

    protected $table = 'fee_refunds';

    /** Always approved, by fees.refund.approve, never by its maker (design 6.3, D25, D34). */
    public function approvalRule(): ApprovalRule
    {
        return new ApprovalRule(FeesPermission::REFUND_APPROVE);
    }

    /**
     * A refund asked now by $userId under $id (the form's): $amount of $line's advance, with $reason. The maker and
     * the time are set here, never from input (they are not fillable).
     */
    public static function submit(FeePaymentLine $line, Money $amount, string $reason, string $id, string $userId): self
    {
        $refund = (new self)->forceFill([
            'id' => $id,
            'student_id' => $line->student_id,
            'fee_payment_line_id' => $line->id,
            'amount' => $amount,
            'reason' => $reason,
            'status' => RefundStatus::Submitted,
            'submitted_by_user_id' => $userId,
            'submitted_at' => now(),
        ]);
        $refund->save();

        return $refund;
    }

    public function makerUserId(): ?string
    {
        return $this->submitted_by_user_id;
    }

    /** No threshold: every refund waits for the principal (D25). */
    public function approvalAmount(): ?Money
    {
        return null;
    }

    /** @return BelongsTo<FeePaymentLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(FeePaymentLine::class, 'fee_payment_line_id');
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

    /** @return array<string, string> */
    protected function auditStatusVerbs(): array
    {
        return [
            RefundStatus::Approved->value => 'approved',
            RefundStatus::Rejected->value => 'rejected',
            RefundStatus::Paid->value => 'paid',
            RefundStatus::Void->value => 'voided',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => MoneyCast::class,
            'method' => RefundMethod::class,
            'paid_on' => 'immutable_date',
            'status' => RefundStatus::class,
            'submitted_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'decision' => ApprovalDecision::class,
            'voided_at' => 'immutable_datetime',
        ];
    }
}
