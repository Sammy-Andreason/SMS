<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\Database\Factories\FeeAdjustmentRequestFactory;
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
 * A request to cancel or write off a charge, waiting for the principal (design 3.6, 6.3; plan N3): CancelCharge writes
 * one for a charge that is paid in part or more, or older than its issue month, and RequestWriteOff for every
 * write-off (D26). Approved (ApproveAdjustmentRequest: the adjustment written and posted) or rejected
 * (RejectAdjustmentRequest), never by its maker (D34). A decided request never changes; a charge has one submitted
 * at a time. Auditable writes `fees.adjustment_request.created`, `.approved` and `.rejected`; the Actions write the
 * design's named events (`fees.charge.cancelled`, `fees.writeoff.approved|rejected`, `fees.cancellation.rejected`).
 *
 * @property string $id
 * @property string $school_id
 * @property string $fee_charge_id
 * @property AdjustmentKind $kind
 * @property Money $amount the gross it takes off the charge
 * @property CarbonImmutable|null $months_from a cancellation of the charge's months from this one
 * @property CarbonImmutable|null $leaving_from a leaver's settlement, from this month (C11: copied onto the adjustment)
 * @property CarbonImmutable|null $leaving_to a returned student's months away, to this month (C12, C11 M6: copied too)
 * @property CarbonImmutable|null $left_on a leaver's settlement: the day the student left (copied too)
 * @property string $reason
 * @property AdjustmentRequestStatus $status
 * @property string|null $submitted_by_user_id
 * @property CarbonImmutable|null $submitted_at
 * @property string|null $decided_by_user_id
 * @property CarbonImmutable|null $decided_at
 * @property ApprovalDecision|null $decision
 * @property string|null $decision_reason
 * @property-read FeeCharge $charge
 * @property-read User $maker the user who submitted it
 */
#[Fillable(['fee_charge_id', 'kind', 'amount', 'months_from', 'reason', 'status', 'leaving_from', 'leaving_to', 'left_on'])]
#[Classified(DataClass::Master)]
#[UseFactory(FeeAdjustmentRequestFactory::class)]
class FeeAdjustmentRequest extends Model implements Approvable
{
    /** @use HasFactory<FeeAdjustmentRequestFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'fee_adjustment_requests';

    /** Always approved, never by its maker: a cancellation by fees.cancellation.approve, a write-off by fees.writeoff.approve (design 6.3, D26, D34). */
    public function approvalRule(): ApprovalRule
    {
        return new ApprovalRule($this->kind->approvePermission());
    }

    /**
     * A request submitted now by $userId under $id (the form's): of $charge, of $kind, for $amount (the gross it
     * takes off), from $monthsFrom for a cancellation of later months, with $reason. The maker and the time are set
     * here, never from input (they are not fillable).
     */
    public static function submit(FeeCharge $charge, AdjustmentKind $kind, Money $amount, ?CarbonImmutable $monthsFrom, string $reason, string $id, string $userId, ?CarbonImmutable $leavingFrom = null, ?CarbonImmutable $leftOn = null, ?CarbonImmutable $leavingTo = null): self
    {
        $request = new self([
            'fee_charge_id' => $charge->id,
            'kind' => $kind,
            'amount' => $amount,
            'months_from' => $monthsFrom?->toDateString(),
            'leaving_from' => $leavingFrom?->toDateString(),
            'leaving_to' => $leavingTo?->toDateString(),
            'left_on' => $leftOn?->toDateString(),
            'reason' => $reason,
            'status' => AdjustmentRequestStatus::Submitted,
        ]);
        $request->id = $id;
        $request->forceFill(['submitted_by_user_id' => $userId, 'submitted_at' => now()])->save();

        return $request;
    }

    public function makerUserId(): ?string
    {
        return $this->submitted_by_user_id;
    }

    /** No threshold: every request waits for the principal. */
    public function approvalAmount(): ?Money
    {
        return null;
    }

    /** @return BelongsTo<FeeCharge, $this> */
    public function charge(): BelongsTo
    {
        return $this->belongsTo(FeeCharge::class, 'fee_charge_id');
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
            AdjustmentRequestStatus::Approved->value => 'approved',
            AdjustmentRequestStatus::Rejected->value => 'rejected',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => AdjustmentKind::class,
            'amount' => MoneyCast::class,
            'months_from' => 'immutable_date',
            'leaving_from' => 'immutable_date',
            'leaving_to' => 'immutable_date',
            'left_on' => 'immutable_date',
            'status' => AdjustmentRequestStatus::class,
            'submitted_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'decision' => ApprovalDecision::class,
        ];
    }
}
