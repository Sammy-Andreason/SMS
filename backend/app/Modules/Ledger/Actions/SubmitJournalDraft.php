<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Actions\Concerns\HandlesJournalDrafts;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\JournalDraftStatus;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\JournalDraft;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Submits a manual journal draft for the principal's decision (design 6.3; D42): while the school wants approval, and
 * always for a line on a control account (ruling R1); otherwise refused (`form|ledger.manual.approval_off`: the draft
 * simply posts). Refused unless it is still a draft (`form|ledger.manual.not_a_draft`) and passes the post-time checks
 * (HandlesJournalDrafts::assertPostable(): for a control line its override reason and its party, not that the maker
 * holds the override; its date not after today, not before the switch-over and in an open month; no line on
 * accumulated surplus), so the principal never approves one that cannot post. Its submitter is the signed-in user.
 * Auditable writes `ledger.journal_draft.submitted`. ledger.journal.post. Locks: the draft FOR UPDATE, each account
 * FOR SHARE.
 */
final readonly class SubmitJournalDraft
{
    use HandlesJournalDrafts;

    public function __construct(private CurrentSchool $current, private ChartAccounts $chart, private Settings $settings) {}

    public function handle(JournalDraft $draft): JournalDraft
    {
        $access = AccessContext::require(LedgerPermission::JOURNAL_POST);
        $this->current->require();

        return Transactions::run(function () use ($draft, $access): JournalDraft {
            $locked = self::lockDraft($draft);
            if (! $locked->status->isEditable()) {
                throw new FieldError('form', 'ledger.manual.not_a_draft');
            }
            if (! $locked->needsApproval($this->settings->bool(JournalDraft::NEEDS_APPROVAL_SETTING))) {
                throw new FieldError('form', 'ledger.manual.approval_off');
            }
            self::assertPostable($locked, $this->chart);

            $locked->forceFill(['status' => JournalDraftStatus::Submitted, 'submitted_by_user_id' => $access->userId, 'submitted_at' => now()])->save();
            self::sync($draft, $locked);

            return $locked;
        });
    }
}
