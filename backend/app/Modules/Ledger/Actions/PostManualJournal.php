<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Actions\Concerns\HandlesJournalDrafts;
use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\JournalDraftStatus;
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
 * other module can reach). Refused: a draft posted already or rejected (`form|ledger.manual.not_a_draft`); with the
 * school's approval switched on, one the principal has not approved, and a submitted or rejected one at any time
 * (`form|ledger.manual.not_approved`); then assertPostable()'s checks (balanced, accounts, the control override and a
 * reason, parties); and the Poster's (a closed month, `entry_date|ledger.period_closed`; accumulated surplus). Money
 * accounts are allowed (design 3.11: a correction, an owner's deposit). The draft becomes posted, by whom and when.
 * Audits `ledger.journal.posted`, and `ledger.control.overridden` with the reason when a line is on a control account.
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
        $access = AccessContext::require(self::POST_PERMISSION);
        $this->current->require();

        return Transactions::run(function () use ($draft, $access): JournalRef {
            $locked = self::lockDraft($draft);
            if ($locked->status === JournalDraftStatus::Posted) {
                throw new FieldError('form', 'ledger.manual.not_a_draft');
            }
            $mayPost = $this->settings->bool(self::NEEDS_APPROVAL)
                ? [JournalDraftStatus::Approved]
                : [JournalDraftStatus::Draft, JournalDraftStatus::Approved];
            if (! in_array($locked->status, $mayPost, true)) {
                throw new FieldError('form', 'ledger.manual.not_approved');
            }

            $control = self::assertPostable($locked, $access, $this->chart);

            $ref = $this->poster->postManual(new PostingRequest(
                $locked->entry_date,
                $locked->description,
                self::SOURCE_TYPE,
                $locked->id,
                self::EVENT,
                array_values($locked->lines->map(fn (JournalDraftLine $line): PostingLine => new PostingLine(
                    AccountRef::id($line->account_id),
                    $line->debit_amount->isPositive() ? Side::Debit : Side::Credit,
                    $line->amount(),
                    $line->party(),
                    $line->memo,
                ))->all()),
            ), $control);

            $locked->forceFill(['status' => JournalDraftStatus::Posted, 'posted_by_user_id' => $access->userId, 'posted_at' => now()])->save();
            $draft->setRawAttributes($locked->getAttributes(), true);

            $this->audit->record('ledger.journal.posted', $locked, after: ['journal_id' => $ref->id, 'journal_no' => $ref->journalNo]);
            if ($control) {
                $this->audit->record('ledger.control.overridden', $locked, after: ['journal_id' => $ref->id, 'journal_no' => $ref->journalNo], reason: $locked->override_reason);
            }

            return $ref;
        });
    }
}
