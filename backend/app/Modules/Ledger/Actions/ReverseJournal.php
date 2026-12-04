<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Actions\Concerns\HandlesJournalDrafts;
use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Audit\AuditReason;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Str;

/**
 * Reverses a manual journal (design 3.14: correction by reversing entry only; plan L3) with a reason: its mirror,
 * `(source, 'reversed')`, dated the original's day while its month is open, else today (Poster::reverse). Only a
 * manual journal here (L4 adds the opening one): a journal posted from a document is reversed by voiding that
 * document (`journal|ledger.reverse.by_document`), and a reversal is not reversed (`journal|ledger.reverse.is_reversal`).
 * Refused twice (`journal|ledger.reverse.already_reversed`), and, for a journal with a line on a control account,
 * without ledger.control.override (`journal|ledger.reverse.control_override`, Review Focus 6). Audits
 * `ledger.journal.reversed` with the reason, on the draft it came from. ledger.journal.post. Locks: the draft FOR
 * UPDATE (two reversals of one journal queue there), then the Poster's.
 */
final readonly class ReverseJournal
{
    use HandlesJournalDrafts;

    /** The event of a manual journal's reversal. */
    public const string EVENT = 'reversed';

    public function __construct(private CurrentSchool $current, private Poster $poster, private AuditWriter $audit) {}

    public function handle(string $journalId, string $reason): JournalRef
    {
        $access = AccessContext::require(self::POST_PERMISSION);
        $this->current->require();
        $reason = AuditReason::normalise($reason) ?? throw new FieldError('reason', 'ledger.reverse.reason_required');

        return Transactions::run(function () use ($journalId, $reason, $access): JournalRef {
            $journal = (Str::isUuid($journalId) ? Journal::query()->find($journalId) : null) ?? throw new FieldError('journal', 'ledger.reverse.not_found');
            if ($journal->kind === JournalKind::Reversal) {
                throw new FieldError('journal', 'ledger.reverse.is_reversal');
            }
            if ($journal->kind !== JournalKind::Manual) {
                throw new FieldError('journal', 'ledger.reverse.by_document');
            }

            $draft = JournalDraft::query()->lockForUpdate()->findOrFail($journal->source_id);
            if (Journal::query()->where('reverses_journal_id', $journal->id)->exists()) {
                throw new FieldError('journal', 'ledger.reverse.already_reversed');
            }
            $control = LedgerAccount::query()->whereIn('id', $journal->lines()->select('account_id'))->where('is_control', true)->exists();
            if ($control && ! $access->can(self::OVERRIDE_PERMISSION)) {
                throw new FieldError('journal', 'ledger.reverse.control_override');
            }

            $reversal = $this->poster->reverse(new JournalRef($journal->id, $journal->journal_no, $journal->entry_date), null, $reason, self::EVENT);
            $this->audit->record('ledger.journal.reversed', $draft, after: ['journal_id' => $journal->id, 'journal_no' => $journal->journal_no, 'reversal_no' => $reversal->journalNo], reason: $reason);

            return $reversal;
        });
    }
}
