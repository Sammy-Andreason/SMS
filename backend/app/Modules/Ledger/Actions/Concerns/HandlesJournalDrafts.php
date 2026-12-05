<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions\Concerns;

use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\JournalDraftStatus;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Ledger\Models\JournalDraftLine;
use App\Modules\Ledger\Queries\Schema\JournalTriggers;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Approvals\ApprovalRefused;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\PartyLabels;

/**
 * What the manual journal draft Actions share (design 3.11, 6.3; plan L3, M8): the draft locked (FOR UPDATE, design
 * 5.5's document step), the checks a draft passes before it is submitted or posted, a decision, and the caller's
 * draft brought up to date.
 */
trait HandlesJournalDrafts
{
    /** $draft read again under FOR UPDATE, with its lines and their accounts. */
    private static function lockDraft(JournalDraft $draft): JournalDraft
    {
        return JournalDraft::query()->with('lines.account')->lockForUpdate()->findOrFail($draft->id);
    }

    /** The caller's $draft as the Action left its locked copy. */
    private static function sync(JournalDraft $draft, JournalDraft $locked): void
    {
        $draft->setRawAttributes($locked->getAttributes(), true);
    }

    /**
     * Refuses a draft that could not post (also at submit, so the principal never approves one that cannot): two
     * lines or more whose debits equal their credits (`ledger.manual.unbalanced`); every account live and postable,
     * held FOR SHARE (`ledger.manual.account_not_postable`); a line on a control account only with an override reason
     * (`ledger.manual.control_reason`); a party on exactly the lines of a control account, of its kind
     * (`ledger.manual.party_required`, `ledger.manual.party_not_allowed`), and one the school knows
     * (`lines|ledger.manual.party_unknown`); then its date and the surplus line, as the Poster would
     * (assertDatePostable()). Who may post or approve it is the Actions' own check.
     */
    private static function assertPostable(JournalDraft $locked, ChartAccounts $chart): void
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

        if ($locked->override_reason === null && $lines->contains(fn (JournalDraftLine $line): bool => $line->account->is_control)) {
            throw new FieldError('form', 'ledger.manual.control_reason');
        }

        foreach ($lines as $line) {
            $kind = $line->account->party_kind;
            if ($kind !== null && $line->party_kind !== $kind) {
                throw new FieldError('form', 'ledger.manual.party_required');
            }
            if ($kind === null && $line->party_id !== null) {
                throw new FieldError('form', 'ledger.manual.party_not_allowed');
            }
        }
        self::assertKnownParties($lines->map(fn (JournalDraftLine $line): ?PartyRef => $line->party())->all());
        self::assertDatePostable($locked, $chart);
    }

    /**
     * Refuses what the Poster would refuse of the draft's date and lines (phase L review I2a), so a draft is never
     * submitted, so never approved, that cannot post: dated after the school's today (`entry_date|ledger.manual.date_future`,
     * ruling m1: a journal is never posted ahead), before the switch-over (`entry_date|ledger.before_switch_over`;
     * Books setup not complete: `form|ledger.books.not_set_up`), in a month that is not open or in no month of the books
     * (`entry_date|ledger.period_closed`; no lock: the Poster takes the month's at post), or with a line on accumulated
     * surplus, the opening journal's only (`form|ledger.surplus_opening_only`).
     */
    private static function assertDatePostable(JournalDraft $locked, ChartAccounts $chart): void
    {
        $date = $locked->entry_date->toDateString();
        if ($date > app(SchoolClock::class)->today()->toDateString()) {
            throw new FieldError('entry_date', 'ledger.manual.date_future');
        }
        $switchOver = app(BooksSetup::class)->switchOverDate();
        if ($switchOver === null) {
            throw new FieldError('form', 'ledger.books.not_set_up');
        }
        if ($date < $switchOver->toDateString()) {
            throw new FieldError('entry_date', 'ledger.before_switch_over');
        }
        if (! app(Periods::class)->isOpen($locked->entry_date)) {
            throw new FieldError('entry_date', 'ledger.period_closed');
        }
        $surplus = $chart->idForSystemKey(JournalTriggers::ACCUMULATED_SURPLUS);
        if ($surplus !== null && $locked->lines->contains(fn (JournalDraftLine $line): bool => $line->account_id === $surplus)) {
            throw new FieldError('form', 'ledger.surplus_opening_only');
        }
    }

    /**
     * Refuses a party no module of the school names (`lines|ledger.manual.party_unknown`): a random id, another
     * school's, or one of a kind whose module is off (L3 review I2).
     *
     * @param  array<array-key, PartyRef|null>  $parties
     */
    private static function assertKnownParties(array $parties): void
    {
        $byKind = [];
        foreach ($parties as $party) {
            if ($party !== null) {
                $byKind[$party->kind->value][] = $party->id;
            }
        }
        foreach ($byKind as $kind => $ids) {
            if (array_diff($ids, app(PartyLabels::class)->known($kind, $ids)) !== []) {
                throw new FieldError('lines', 'ledger.manual.party_unknown');
            }
        }
    }

    /**
     * A submitted draft decided by the signed-in user (design 6.3): locked, refused unless it still waits
     * (`decision|ledger.manual.not_submitted`: a second click, or another approver first), asked of the guard (the
     * permission, never the submitter, D34), never by its author or any editor either (review m2, re-review I1b),
     * then moved to approved or
     * rejected with the reason on its audit event.
     */
    private static function decide(ApprovalGuard $guard, JournalDraft $draft, ApprovalDecision $decision, ?string $reason = null): JournalDraft
    {
        $userId = AccessContext::requireUser()->userId;
        $locked = self::lockDraft($draft);
        if ($locked->status !== JournalDraftStatus::Submitted) {
            throw new FieldError('decision', 'ledger.manual.not_submitted');
        }
        $guard->assertMayDecide($locked);
        if (in_array($userId, $locked->makers(), true)) {
            throw new ApprovalRefused(ApprovalRefused::MAKER);
        }

        $locked->forceFill([
            'decided_by_user_id' => $userId,
            'decided_at' => now(),
            'decision' => $decision,
            'decision_reason' => $reason,
            'status' => $decision === ApprovalDecision::Approved ? JournalDraftStatus::Approved : JournalDraftStatus::Rejected,
        ])->withAuditReason($reason)->save();
        self::sync($draft, $locked);

        return $locked;
    }
}
