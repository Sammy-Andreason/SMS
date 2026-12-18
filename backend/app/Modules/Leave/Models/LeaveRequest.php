<?php

declare(strict_types=1);

namespace App\Modules\Leave\Models;

use App\Modules\Leave\Database\Factories\LeaveRequestFactory;
use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\People\Models\Staff;
use App\Platform\Approvals\Approvable;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalRule;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A staff member's leave request (plan L2 makes the table; L4 asks, L5 decides): its type, first and last day, a half
 * day, its days (a multiple of 0.5), the leave year it is charged to, the reason, and where it stands. While it waits
 * its days are held back from the balance (LeaveBalances::available). Approvable (N11): a holder of
 * leave.request.decide who did not submit it decides it, with no threshold (ApproveLeave, RejectLeave; the approvals
 * inbox counts it in LeaveRequestsQueue).
 *
 * @property string $id
 * @property string $school_id
 * @property string $staff_id
 * @property string $leave_type_id
 * @property CarbonImmutable $from_date
 * @property CarbonImmutable $to_date
 * @property bool $half_day
 * @property float $days
 * @property int $leave_year
 * @property string $reason
 * @property LeaveRequestStatus $status
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $submitted_by_user_id
 * @property CarbonImmutable|null $submitted_at
 * @property string|null $decided_by_user_id
 * @property CarbonImmutable|null $decided_at
 * @property ApprovalDecision|null $decision
 * @property string|null $decision_reason
 * @property Carbon|null $created_at
 * @property-read Staff $staff
 * @property-read LeaveType $type
 * @property-read User|null $decider
 */
#[Fillable(['staff_id', 'leave_type_id', 'from_date', 'to_date', 'half_day', 'days', 'leave_year', 'reason', 'status', 'cancelled_at'])]
#[Classified(DataClass::Master)]
#[UseFactory(LeaveRequestFactory::class)]
class LeaveRequest extends Model implements Approvable
{
    /** @use HasFactory<LeaveRequestFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'leave_requests';

    public function approvalRule(): ApprovalRule
    {
        return new ApprovalRule(LeavePermission::REQUEST_DECIDE);
    }

    /** The user who asked (AskLeave, the staff member themselves). */
    public function makerUserId(): ?string
    {
        return $this->submitted_by_user_id;
    }

    /** Leave is days, not money: no threshold. */
    public function approvalAmount(): ?Money
    {
        return null;
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /** @return BelongsTo<LeaveType, $this> */
    public function type(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class, 'leave_type_id');
    }

    /**
     * The user who approved or rejected it.
     *
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'from_date' => 'immutable_date',
            'to_date' => 'immutable_date',
            'half_day' => 'boolean',
            'days' => 'float',
            'leave_year' => 'integer',
            'status' => LeaveRequestStatus::class,
            'cancelled_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'decision' => ApprovalDecision::class,
        ];
    }
}
