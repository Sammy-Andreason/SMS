<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions\Concerns;

use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\JournalDraftStatus;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Ledger\Models\JournalDraftLine;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use Illuminate\Support\Facades\Auth;

/**
 * What the manual journal Actions share (design 3.11, 6.3; plan L3, M8): the draft locked (FOR UPDATE, design 5.5's
 * document step), the checks a draft passes before it is submitted or posted, and a decision.
 */
trait HandlesJournalDrafts
{
    /** The manual journals' own permission (D33: the accountant's). */
    public const string POST_PERMISSION = 'ledger.journal.post';

    /** Lets a manual journal touch a control account (D33, D42: the principal's), with a reason. */
    public const string OVERRIDE_PERMISSION = 'ledger.control.override';

    /** D42: whether a draft waits for the principal before it posts. */
    public const string NEEDS_APPROVAL = 'ledger.manual_journal.needs_approval';

    /** $draft read again under FOR UPDATE, with its lines and their accounts. */
    private static function lockDraft(JournalDraft $draft): JournalDraft
    {
        return JournalDraft::query()->with('lines.account')->lockForUpdate()->findOrFail($draft->id);
    }

    /**
     * Refuses a draft that could not post as $access (also at submit, so the principal never approves one that
     * cannot): two lines or more whose debits equal their credits (`ledger.manual.unbalanced`); every account live
     * and postable, held FOR SHARE (`ledger.manual.account_not_postable`); a line on a control account only with
     * ledger.control.override and an override reason (`ledger.manual.control_account`, Review Focus 6); and a party
     * on exactly the lines of a control account, of its kind (`ledger.manual.party_required`,
     * `ledger.manual.party_not_allowed`). Returns whether a line is on a control account.
     */
    private static function assertPostable(JournalDraft $locked, AccessContext $access, ChartAccounts $chart): bool
    {
        $lines = $locked->lines;
        $debits = Money::sum($lines->map(fn (JournalDraftLine $line): Money => $line->debit_amount));
        $credits = Money::sum($lines->map(fn (JournalDraftLine $line): Money => $line->credit_amount));
        if ($lines->count() < 2 || ! $debits->equals($credits)) {
            throw new FieldError('form', 'ledger.manual.unbalanced');
        }

        foreach ($lines as $line) {
            if (! $chart->lockPostable($line->account_id)) {
                throw new FieldError('form', 'ledger.manual.account_not_postable');
            }
        }

        $control = $lines->contains(fn (JournalDraftLine $line): bool => $line->account->is_control);
        if ($control && (! $access->can(self::OVERRIDE_PERMISSION) || $locked->override_reason === null)) {
            throw new FieldError('form', 'ledger.manual.control_account');
        }

        foreach ($lines as $line) {
            $account = $line->account;
            if ($account->party_kind !== null && $line->party_kind !== $account->party_kind) {
                throw new FieldError('form', 'ledger.manual.party_required');
            }
            if ($account->party_kind === null && $line->party_id !== null) {
                throw new FieldError('form', 'ledger.manual.party_not_allowed');
            }
        }

        return $control;
    }

    /**
     * A submitted draft decided by the signed-in user (design 6.3): locked, refused unless it still waits
     * (`decision`, `ledger.manual.not_submitted`: a second click, or another approver first), asked of the guard (the
     * permission, never the maker, D34), then moved to approved or rejected with the reason on its audit event.
     */
    private static function decide(ApprovalGuard $guard, JournalDraft $draft, ApprovalDecision $decision, ?string $reason = null): JournalDraft
    {
        $locked = self::lockDraft($draft);
        if ($locked->status !== JournalDraftStatus::Submitted) {
            throw new FieldError('decision', 'ledger.manual.not_submitted');
        }
        $guard->assertMayDecide($locked);

        $locked->forceFill([
            'decided_by_user_id' => Auth::id(),
            'decided_at' => now(),
            'decision' => $decision,
            'decision_reason' => $reason,
            'status' => $decision === ApprovalDecision::Approved ? JournalDraftStatus::Approved : JournalDraftStatus::Rejected,
        ])->withAuditReason($reason)->save();

        return $locked;
    }
}
