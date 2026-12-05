<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\Database\Factories\JournalDraftFactory;
use App\Modules\Ledger\JournalDraftStatus;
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
 * A manual journal being prepared (design 3.11; D42; plan L3, M8): written by the accountant (SaveJournalDraft,
 * CopyJournalDraft), posted as one journal of kind manual (PostManualJournal, P18). While the school wants approval,
 * or when a line is on a control account (ruling R1), it is submitted and decided by the principal first
 * (SubmitJournalDraft, ApproveJournalDraft, RejectJournalDraft; never by its author, any editor or its submitter). Auditable
 * writes `ledger.journal_draft.created`, `.updated`, `.submitted`, `.approved`, `.rejected`, `.posted` and `.discarded`
 * (DiscardJournalDraft, with its reason);
 * PostManualJournal writes the design's `ledger.journal.posted` itself.
 *
 * @property string $id
 * @property string $school_id
 * @property CarbonImmutable $entry_date
 * @property string $description
 * @property Money $total_amount the larger of its debits and its credits
 * @property JournalDraftStatus $status
 * @property string|null $override_reason why a line touches a control account
 * @property string|null $posted_by_user_id
 * @property CarbonImmutable|null $posted_at
 * @property string|null $created_by_user_id its author (null only for a draft written before it was kept)
 * @property string|null $updated_by_user_id its last editor (null only for a draft written before it was kept)
 * @property list<string> $editor_user_ids every user who saved it, in the order they first did
 * @property string|null $submitted_by_user_id
 * @property CarbonImmutable|null $submitted_at
 * @property string|null $decided_by_user_id
 * @property CarbonImmutable|null $decided_at
 * @property ApprovalDecision|null $decision
 * @property string|null $decision_reason
 * @property-read Collection<int, JournalDraftLine> $lines
 * @property-read User|null $maker the user who submitted it
 */
#[Fillable(['entry_date', 'description', 'total_amount', 'status', 'override_reason'])]
#[Classified(DataClass::Master)]
#[UseFactory(JournalDraftFactory::class)]
class JournalDraft extends Model implements Approvable
{
    /** @use HasFactory<JournalDraftFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    /** D42: whether every draft waits for the principal before it posts (a control line's always does). */
    public const string NEEDS_APPROVAL_SETTING = 'ledger.manual_journal.needs_approval';

    protected $table = 'journal_drafts';

    /** A new draft has no editors yet, as the column's default says. */
    protected $attributes = ['editor_user_ids' => '[]'];

    /** Decided by a holder of ledger.control.override, never by its maker (design 6.3, D34); no threshold. */
    public function approvalRule(): ApprovalRule
    {
        return new ApprovalRule(LedgerPermission::CONTROL_OVERRIDE);
    }

    /**
     * Who counts as its maker, so never decides it (D34; review m2, re-review I1b): its author, every user who ever
     * saved it, its last editor (all that is known of a draft written before its editors were kept: fix round 4) and
     * its submitter, as far as known. A copy starts with those of the draft it copies (CopyJournalDraft).
     *
     * @return list<string>
     */
    public function makers(): array
    {
        return array_values(array_unique(array_filter([$this->created_by_user_id, ...$this->editor_user_ids, $this->updated_by_user_id, $this->submitted_by_user_id], is_string(...))));
    }

    /**
     * The drafts waiting for $userId's decision (phase L review m4): submitted, and never one they made, as makers()
     * counts them: its submitter, its author, its last editor or any of its editors (D34; review m2, re-review I1b,
     * fix round 4). The one query for the approvals screen and E5's approvals count. Whether $userId may decide at
     * all (ledger.control.override) is the caller's to ask.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function awaitingDecisionBy(Builder $query, string $userId): void
    {
        $query->where('journal_drafts.status', JournalDraftStatus::Submitted)
            ->where('journal_drafts.submitted_by_user_id', '!=', $userId)
            ->where(fn (Builder $mine) => $mine->whereNull('journal_drafts.created_by_user_id')->orWhere('journal_drafts.created_by_user_id', '!=', $userId))
            ->where(fn (Builder $mine) => $mine->whereNull('journal_drafts.updated_by_user_id')->orWhere('journal_drafts.updated_by_user_id', '!=', $userId))
            ->whereJsonDoesntContain('journal_drafts.editor_user_ids', $userId);
    }

    /** Whether a line is on a control account (receivable, advance, payable). */
    public function hasControlLine(): bool
    {
        return LedgerAccount::anyControl(array_values($this->lines->map(fn (JournalDraftLine $line): string => $line->account_id)->all()));
    }

    /** Whether it waits for the principal before it posts: while the school wants approval ($setting), or for a control line. */
    public function needsApproval(bool $setting): bool
    {
        return $setting || $this->hasControlLine();
    }

    /** Whether it may post now: approved, or a draft that needs no approval. */
    public function mayPost(bool $setting): bool
    {
        return $this->status === JournalDraftStatus::Approved || ($this->status->isEditable() && ! $this->needsApproval($setting));
    }

    public function makerUserId(): ?string
    {
        return $this->submitted_by_user_id;
    }

    /** No threshold: with approval switched on, every manual journal waits for the principal (D42). */
    public function approvalAmount(): ?Money
    {
        return null;
    }

    /** @return HasMany<JournalDraftLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(JournalDraftLine::class)->orderBy('line_no');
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
            JournalDraftStatus::Submitted->value => 'submitted',
            JournalDraftStatus::Approved->value => 'approved',
            JournalDraftStatus::Rejected->value => 'rejected',
            JournalDraftStatus::Posted->value => 'posted',
            JournalDraftStatus::Discarded->value => 'discarded',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'entry_date' => 'immutable_date',
            'editor_user_ids' => 'array',
            'total_amount' => MoneyCast::class,
            'status' => JournalDraftStatus::class,
            'posted_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'decision' => ApprovalDecision::class,
        ];
    }
}
