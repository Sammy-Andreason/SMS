<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Models\OpeningEntry;
use App\Modules\Ledger\Queries\OpeningReads;
use App\Modules\Ledger\Support\OpeningMonth;
use App\Platform\Audit\AuditReason;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

/**
 * Reverses a manual journal (design 3.14: correction by reversing entry only; plan L3) with a reason: its mirror,
 * `(source, 'reversed')`, dated the original's day while its month is open, else today (Poster::reverse). A manual
 * journal, or the ledger's opening journal (plan L4: the correction path is reverse, fix the figures, post again),
 * only while the switch-over month is open (`journal|ledger.opening.month_closed`), so dated the switch-over date,
 * under the opening lock and audited on its opening entry. A journal posted from a document (another module's opening
 * document too) is reversed by voiding that document (`journal|ledger.reverse.by_document`), and a reversal is not
 * reversed (`journal|ledger.reverse.is_reversal`);
 * refused twice (`journal|ledger.reverse.already_reversed`). Who may: ledger.journal.post for a journal on ordinary
 * accounts; for one with a line on a control account, ledger.control.override alone (ruling R1: the principal
 * reverses it; `journal|ledger.reverse.control_override` for anyone else), audited `ledger.control.overridden` with
 * the reversal's reason. Audits `ledger.journal.reversed` with the reason, on the draft it came from. Locks: the
 * draft FOR UPDATE (two reversals of one journal queue there), then the Poster's.
 */
final readonly class ReverseJournal
{
    /** The event of a manual journal's reversal. */
    public const string EVENT = 'reversed';

    public function __construct(private CurrentSchool $current, private Poster $poster, private AuditWriter $audit, private OpeningMonth $month) {}

    public function handle(string $journalId, string $reason): JournalRef
    {
        $access = AccessContext::requireAny(LedgerPermission::JOURNAL_POST, LedgerPermission::CONTROL_OVERRIDE);
        $this->current->require();
        $reason = AuditReason::normalise($reason) ?? throw new FieldError('reason', 'ledger.reverse.reason_required');

        return Transactions::run(function () use ($journalId, $reason, $access): JournalRef {
            $journal = (Str::isUuid($journalId) ? Journal::query()->find($journalId) : null) ?? throw new FieldError('journal', 'ledger.reverse.not_found');
            if ($journal->kind === JournalKind::Reversal) {
                throw new FieldError('journal', 'ledger.reverse.is_reversal');
            }
            if (! self::reversible($journal)) {
                throw new FieldError('journal', 'ledger.reverse.by_document');
            }

            if (self::isOpening($journal)) {
                OpeningReads::lock($journal->school_id);
                $subject = OpeningEntry::query()->findOrFail($journal->source_id);
                if ($this->month->lockOpen() === null) {
                    throw new FieldError('journal', 'ledger.opening.month_closed');
                }
            } else {
                $subject = JournalDraft::query()->lockForUpdate()->findOrFail($journal->source_id);
            }
            if (Journal::query()->where('reverses_journal_id', $journal->id)->exists()) {
                throw new FieldError('journal', 'ledger.reverse.already_reversed');
            }
            $control = self::overridesControl($journal);
            if ($control && ! $access->can(LedgerPermission::CONTROL_OVERRIDE)) {
                throw new FieldError('journal', 'ledger.reverse.control_override');
            }
            if (! $control && ! $access->can(LedgerPermission::JOURNAL_POST)) {
                throw new AuthorizationException;
            }

            $reversal = $this->poster->reverse(new JournalRef($journal->id, $journal->journal_no, $journal->entry_date), null, $reason, self::EVENT);
            $after = ['journal_id' => $journal->id, 'journal_no' => $journal->journal_no, 'reversal_no' => $reversal->journalNo];
            $this->audit->record('ledger.journal.reversed', $subject, after: $after, reason: $reason);
            if ($control) {
                $this->audit->record('ledger.control.overridden', $subject, after: $after, reason: $reason);
            }

            return $reversal;
        });
    }

    /**
     * Whether $journal is reversed here at all (the journal page asks too): a manual journal or the ledger's opening
     * journal; one posted from a document is reversed by voiding that document.
     */
    public static function reversible(Journal $journal): bool
    {
        return $journal->kind === JournalKind::Manual || self::isOpening($journal);
    }

    /** Whether $journal is the ledger's opening journal (P19): never another module's opening document, kind opening too. */
    public static function isOpening(Journal $journal): bool
    {
        return $journal->kind === JournalKind::Opening && $journal->source_type === OpeningEntry::SOURCE_TYPE;
    }

    /** Whether $journal has a line on a control account: who may reverse it (the journal page asks too). */
    public static function overridesControl(Journal $journal): bool
    {
        return LedgerAccount::anyControl(array_values($journal->lines()->get(['account_id'])->map(fn (JournalLine $line): string => $line->account_id)->all()));
    }
}
