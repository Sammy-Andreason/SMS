<?php

declare(strict_types=1);

namespace App\Modules\Payables\Models;

use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Database\Factories\BillFactory;
use App\Modules\Payables\PayablesPermission;
use App\Platform\Approvals\Approvable;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalRule;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Files\Models\StoredFile;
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
 * A supplier's bill (design 3.9, 6.3; D37, D38, D40; plan E2a, M8, M9): written by the accountant (SaveBill, CopyBill),
 * submitted (SubmitBill) and approved at once at or below the school's approval limit, or decided by the principal
 * above it (ApproveBill, RejectBill; never by its maker, D34). Approval posts P11 (Posting\BillApproved) on its entry
 * date. Auditable writes `payables.bill.created`, `.updated`, `.submitted`, `.approved`, `.rejected` and `.voided`.
 *
 * @property string $id
 * @property string $school_id
 * @property string $supplier_id
 * @property string|null $supplier_bill_no the supplier's own number for it
 * @property CarbonImmutable $bill_date the supplier's date, kept for ageing
 * @property CarbonImmutable $due_on
 * @property string $description
 * @property Money $total_amount its lines' sum
 * @property string|null $photo_file_id the paper bill, photographed
 * @property BillStatus $status
 * @property CarbonImmutable|null $entry_date the day it posted, once approved
 * @property bool $is_opening owed at the switch-over (E2b)
 * @property string|null $submitted_by_user_id
 * @property CarbonImmutable|null $submitted_at
 * @property string|null $decided_by_user_id
 * @property CarbonImmutable|null $decided_at
 * @property ApprovalDecision|null $decision
 * @property string|null $decision_reason
 * @property CarbonImmutable|null $voided_at
 * @property string|null $voided_by_user_id
 * @property string|null $void_reason
 * @property-read Collection<int, BillLine> $lines
 * @property-read Supplier $supplier
 * @property-read StoredFile|null $photo
 * @property-read User|null $maker the user who submitted it
 */
#[Fillable(['supplier_id', 'supplier_bill_no', 'bill_date', 'due_on', 'description', 'total_amount', 'photo_file_id', 'status'])]
#[Classified(DataClass::Master)]
#[UseFactory(BillFactory::class)]
class Bill extends Model implements Approvable
{
    /** @use HasFactory<BillFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    /** D40: above this the principal decides; at or below it a bill is approved when it is submitted. */
    public const string APPROVAL_LIMIT_SETTING = 'payables.bill.approval_limit';

    /** D40: a bill is submitted only with its photo while this is on. */
    public const string PHOTO_REQUIRED_SETTING = 'payables.bill.photo_required';

    protected $table = 'bills';

    /** Decided by a holder of payables.bill.approve above the limit, never by its maker (design 6.3, D34, D40). */
    public function approvalRule(): ApprovalRule
    {
        return new ApprovalRule(PayablesPermission::BILL_APPROVE, self::APPROVAL_LIMIT_SETTING);
    }

    public function makerUserId(): ?string
    {
        return $this->submitted_by_user_id;
    }

    public function approvalAmount(): ?Money
    {
        return $this->total_amount;
    }

    /**
     * The bills waiting for $userId's decision: submitted, and never one they submitted (D34). The one query for the
     * approvals screen and E5's approvals count. Whether $userId may decide at all (payables.bill.approve) is the
     * caller's to ask.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function awaitingDecisionBy(Builder $query, string $userId): void
    {
        $query->where('bills.status', BillStatus::Submitted)->where('bills.submitted_by_user_id', '!=', $userId);
    }

    /** @return HasMany<BillLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BillLine::class)->orderBy('line_no');
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<StoredFile, $this> */
    public function photo(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'photo_file_id');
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
            BillStatus::Submitted->value => 'submitted',
            BillStatus::Approved->value => 'approved',
            BillStatus::Rejected->value => 'rejected',
            BillStatus::Void->value => 'voided',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bill_date' => 'immutable_date',
            'due_on' => 'immutable_date',
            'total_amount' => MoneyCast::class,
            'status' => BillStatus::class,
            'entry_date' => 'immutable_date',
            'is_opening' => 'boolean',
            'submitted_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'decision' => ApprovalDecision::class,
            'voided_at' => 'immutable_datetime',
        ];
    }
}
