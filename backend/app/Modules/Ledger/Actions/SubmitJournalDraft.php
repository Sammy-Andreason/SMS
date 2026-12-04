<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Actions\Concerns\HandlesJournalDrafts;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\JournalDraftStatus;
use App\Modules\Ledger\Models\JournalDraft;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Submits a manual journal draft for the principal's decision (design 6.3; D42), used only while the school wants
 * approval (`form|ledger.manual.approval_off` otherwise: the draft simply posts). Refused unless it is still a draft
 * (`form|ledger.manual.not_a_draft`) and could post as its maker (HandlesJournalDrafts::assertPostable()), so the
 * principal never approves one that cannot. Its maker is the user who submits it. Auditable writes
 * `ledger.journal_draft.submitted`. ledger.journal.post. Locks: the draft FOR UPDATE, each account FOR SHARE.
 */
final readonly class SubmitJournalDraft
{
    use HandlesJournalDrafts;

    public function __construct(private CurrentSchool $current, private ChartAccounts $chart, private Settings $settings) {}

    public function handle(JournalDraft $draft): JournalDraft
    {
        $access = AccessContext::require(self::POST_PERMISSION);
        $this->current->require();
        if (! $this->settings->bool(self::NEEDS_APPROVAL)) {
            throw new FieldError('form', 'ledger.manual.approval_off');
        }

        return Transactions::run(function () use ($draft, $access): JournalDraft {
            $locked = self::lockDraft($draft);
            if ($locked->status !== JournalDraftStatus::Draft) {
                throw new FieldError('form', 'ledger.manual.not_a_draft');
            }
            self::assertPostable($locked, $access, $this->chart);

            $locked->forceFill(['status' => JournalDraftStatus::Submitted, 'submitted_by_user_id' => $access->userId, 'submitted_at' => now()])->save();
            $draft->setRawAttributes($locked->getAttributes(), true);

            return $locked;
        });
    }
}
