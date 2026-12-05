<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Actions\Concerns\HandlesJournalDrafts;
use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\JournalDraftStatus;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Ledger\Models\JournalDraftLine;
use App\Modules\Ledger\Posting\LedgerPoster;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Posts a manual journal draft (design 3.11, 4.4 P18; D42; plan L3, M10): its lines as entered, as one journal of
 * kind manual, `('ledger.manual', draft id, 'posted')`, on its entry date, through LedgerPoster::postManual (which no
 * other module can reach). Refused: a posted or discarded draft (`form|ledger.manual.not_a_draft`); one that may not post yet
 * (JournalDraft::mayPost(): while the school wants approval, or for a line on a control account, only an approved
 * one; never a submitted or rejected one: `form|ledger.manual.not_approved`); then assertPostable()'s checks (a date
 * after today, `entry_date|ledger.manual.date_future`; before the switch-over, in a month not open, a line on
 * accumulated surplus); and the Poster's again (a closed month, `entry_date|ledger.period_closed`, under its lock). A control line posts only once
 * approved by a holder of ledger.control.override who is not its maker (ruling R1: the approval is the override).
 * Money accounts are allowed (design 3.11). The draft becomes posted, by whom and when. Audits `ledger.journal.posted`,
 * and for a control line `ledger.control.overridden` with the approver and the override reason.
 * ledger.journal.post. Locks: the draft FOR UPDATE, each account FOR SHARE, then the Poster's (month, counter).
 */
final readonly class PostManualJournal
{
    use HandlesJournalDrafts;

    /** The source type of a manual journal (P18), and its one event. */
    public const string SOURCE_TYPE = 'ledger.manual';

    public const string EVENT = 'posted';

    public function __construct(
        private CurrentSchool $current,
        private LedgerPoster $poster,
        private ChartAccounts $chart,
        private Settings $settings,
        private AuditWriter $audit,
    ) {}

    public function handle(JournalDraft $draft): JournalRef
    {
        $access = AccessContext::require(LedgerPermission::JOURNAL_POST);
        $this->current->require();

        return Transactions::run(function () use ($draft, $access): JournalRef {
            $locked = self::lockDraft($draft);
            if (in_array($locked->status, [JournalDraftStatus::Posted, JournalDraftStatus::Discarded], true)) {
                throw new FieldError('form', 'ledger.manual.not_a_draft');
            }
            if (! $locked->mayPost($this->settings->bool(JournalDraft::NEEDS_APPROVAL_SETTING))) {
                throw new FieldError('form', 'ledger.manual.not_approved');
            }
            self::assertPostable($locked, $this->chart);
            $control = $locked->hasControlLine();
            // The Poster's own guard (phase L review I5): the override is the approval, so only a draft approved by
            // someone is handed it; a control line on any other is refused there too, whatever mayPost() said.
            $approved = $locked->status === JournalDraftStatus::Approved && $locked->decided_by_user_id !== null;

            $ref = $this->poster->postManual(new PostingRequest(
                $locked->entry_date,
                $locked->description,
                self::SOURCE_TYPE,
                $locked->id,
                self::EVENT,
                array_values($locked->lines->map(fn (JournalDraftLine $line): PostingLine => new PostingLine(
                    AccountRef::id($line->account_id),
                    $line->side(),
                    $line->amount(),
                    $line->party(),
                    $line->memo,
                ))->all()),
            ), $approved);

            $locked->forceFill(['status' => JournalDraftStatus::Posted, 'posted_by_user_id' => $access->userId, 'posted_at' => now()])->save();
            self::sync($draft, $locked);

            $journal = ['journal_id' => $ref->id, 'journal_no' => $ref->journalNo];
            $this->audit->record('ledger.journal.posted', $locked, after: $journal);
            if ($control) {
                $this->audit->record('ledger.control.overridden', $locked, after: [...$journal, 'approved_by_user_id' => $locked->decided_by_user_id], reason: $locked->override_reason);
            }

            return $ref;
        });
    }
}
