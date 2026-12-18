<?php

declare(strict_types=1);

namespace App\Modules\Payables\Models;

use App\Modules\Payables\BillApprovalTier;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Database\Factories\BillFactory;
use App\Platform\Approvals\Approvable;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalRule;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Database\VoidColumns;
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
 * @property BillApprovalTier $approval_tier who decides it, set at submit from its amount (pilot plan B1.1), standard by default
 * @property CarbonImmutable|null $entry_date the day it posted, once approved
 * @property bool $is_opening owed at the switch-over (E2b)
 * @property string|null $created_by_user_id its author (null only for a bill written before it was kept)
 * @property string|null $updated_by_user_id its last editor (null only for a bill written before it was kept)
 * @property list<string> $editor_user_ids every user who saved it, in the order they first did
 * @property string|null $submitted_by_user_id
 * @property CarbonImmutable|null $submitted_at
 * @property string|null $decided_by_user_id
 * @property CarbonImmutable|null $decided_at
 * @property ApprovalDecision|null $decision
 * @property string|null $decision_reason
 * @property CarbonImmutable|null $voided_at
 * @property string|null $voided_by_user_id
 * @property string|null $void_reason
 * @property bool $confirmation_required an opening bill that is not paid until it is confirmed (phase E review I1)
 * @property string|null $confirmed_by_user_id who confirmed it, a holder of its tier's permission none of its makers
 * @property CarbonImmutable|null $confirmed_at
 * @property-read Collection<int, BillLine> $lines
 * @property-read Collection<int, BillPaymentAllocation> $allocations what payments put on it (E3), voided ones' too
 * @property-read Supplier $supplier
 * @property-read StoredFile|null $photo
 * @property-read User|null $maker the user who submitted it
 * @property-read User|null $author the user who wrote it (an opening bill's recorder)
 * @property-read User|null $confirmer the user who confirmed an opening bill
 */
#[Fillable(['supplier_id', 'supplier_bill_no', 'bill_date', 'due_on', 'description', 'total_amount', 'photo_file_id', 'status'])]
#[Classified(DataClass::Master)]
#[UseFactory(BillFactory::class)]
class Bill extends Model implements Approvable
{
    /** @use HasFactory<BillFactory> */
    use Auditable, BelongsToSchool, HasFactory, VoidColumns;

    /** D40: above this the principal decides; at or below it a bill is approved when it is submitted. */
    public const string APPROVAL_LIMIT_SETTING = 'payables.bill.approval_limit';

    /**
     * Pilot plan B1.1: above this a bill's tier is high, decided by a holder of payables.bill.approve_high instead of the
     * principal (BillApprovalTier::for()). Not set: every bill is standard.
     */
    public const string PRINCIPAL_LIMIT_SETTING = 'payables.bill.principal_limit';

    /** D40: a bill is submitted only with its photo while this is on. */
    public const string PHOTO_REQUIRED_SETTING = 'payables.bill.photo_required';

    protected $table = 'bills';

    /** A new bill has no editors yet and is of the standard tier, as the columns' defaults say. */
    protected $attributes = ['editor_user_ids' => '[]', 'approval_tier' => 'standard'];

    /**
     * Decided above the approval limit by a holder of its tier's permission (payables.bill.approve, or
     * payables.bill.approve_high above the principal's limit: pilot plan B1.1), never by its maker (design 6.3, D34, D40).
     */
    public function approvalRule(): ApprovalRule
    {
        return new ApprovalRule($this->approval_tier->permission(), self::APPROVAL_LIMIT_SETTING);
    }

    /**
     * Who counts as its maker, so never decides it (D34; the ruling on makers, as journal drafts): its author, every
     * user who ever saved it, its last editor and its submitter, as far as known. A copy starts with those of the
     * rejected bill it copies (CopyBill).
     *
     * @return list<string>
     */
    public function makers(): array
    {
        return array_values(array_unique(array_filter([$this->created_by_user_id, ...$this->editor_user_ids, $this->updated_by_user_id, $this->submitted_by_user_id], is_string(...))));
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
     * Whether it is an opening bill still waiting to be confirmed (phase E review I1): approved and posted, but not paid
     * until a holder of its tier's permission who is none of its makers confirms it (ConfirmOpeningBill). PayBills
     * refuses it; awaitingDecisionBy() lists it.
     */
    public function awaitsConfirmation(): bool
    {
        return $this->is_opening && $this->confirmation_required && $this->confirmed_at === null && $this->status === BillStatus::Approved;
    }

    /**
     * The bills of the tiers $tiers waiting for $userId: submitted and waiting for a decision, or an opening bill waiting
     * to be confirmed (awaitsConfirmation(), phase E review I1); never one they made, as makers() counts them (its
     * submitter, author, last editor or any editor; D34). The one query for the approvals screens and the approvals
     * counts. No tier matches nothing. Whether $userId may decide those tiers (each tier's permission) is the caller's to
     * ask (BillApprovals).
     *
     * @param  Builder<self>  $query
     * @param  list<BillApprovalTier>  $tiers
     */
    #[Scope]
    protected function awaitingDecisionBy(Builder $query, string $userId, array $tiers): void
    {
        $query->whereIn('bills.approval_tier', array_map(fn (BillApprovalTier $tier): string => $tier->value, $tiers))
            ->waitingForDecision($userId)
            ->where(fn (Builder $mine) => $mine->whereNull('bills.created_by_user_id')->orWhere('bills.created_by_user_id', '!=', $userId))
            ->where(fn (Builder $mine) => $mine->whereNull('bills.updated_by_user_id')->orWhere('bills.updated_by_user_id', '!=', $userId))
            ->whereJsonDoesntContain('bills.editor_user_ids', $userId);
    }

    /**
     * Submitted and waiting for a decision (one $notSubmittedBy did not submit, when given), or an opening bill waiting
     * to be confirmed (awaitsConfirmation()): the one statement of "waiting" for awaitingDecisionBy() and
     * BillApprovals::highWaiting() (final review A, m6).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function waitingForDecision(Builder $query, ?string $notSubmittedBy = null): void
    {
        $query->where(fn (Builder $waiting) => $waiting
            ->where(fn (Builder $submitted) => $submitted->where('bills.status', BillStatus::Submitted)
                ->when($notSubmittedBy !== null, fn (Builder $other) => $other->where('bills.submitted_by_user_id', '!=', $notSubmittedBy)))
            ->orWhere(fn (Builder $opening) => $opening->where('bills.status', BillStatus::Approved)->where('bills.is_opening', true)
                ->where('bills.confirmation_required', true)->whereNull('bills.confirmed_at')));
    }

    /** @return HasMany<BillLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BillLine::class)->orderBy('line_no');
    }

    /**
     * Every payment's allocation to it, a voided payment's too (E3); what counts against it is BillReads::paidOn()'s.
     *
     * @return HasMany<BillPaymentAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(BillPaymentAllocation::class);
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

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by_user_id');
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
            'approval_tier' => BillApprovalTier::class,
            'entry_date' => 'immutable_date',
            'is_opening' => 'boolean',
            'confirmation_required' => 'boolean',
            'confirmed_at' => 'immutable_datetime',
            'editor_user_ids' => 'array',
            'submitted_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'decision' => ApprovalDecision::class,
            'voided_at' => 'immutable_datetime',
        ];
    }
}
