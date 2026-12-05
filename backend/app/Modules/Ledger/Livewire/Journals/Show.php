<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire\Journals;

use App\Modules\Ledger\Actions\ReverseJournal;
use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Support\LedgerText;
use App\Modules\Ledger\Support\OpeningMonth;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\AsksToConfirm;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\SourceLinks;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/books/journals/{journal}` (design 7.2): one journal, read only. Its number, date, kind, source and description;
 * its lines (account, party, memo, debit, credit) with their totals; each party by name (PartyLabels), the link to its source document, when the module
 * that owns it is on and the viewer may open it (SourceLinks); who posted it and when; and the journal it reverses, or
 * the one that reverses it. A journal of another school is not found (the route binding is scoped). ledger.journal.view.
 * A manual journal, or the opening journal, not yet reversed offers Reverse, with a reason (ReverseJournal, after a confirm dialog), which then
 * opens the reversal: to a holder of ledger.journal.post, or for one with a line on a control account to a holder of
 * ledger.control.override alone (ruling R1); a journal from a document is reversed by voiding it there.
 */
#[Layout('ui::layouts.school')]
class Show extends Component
{
    use AsksToConfirm, HandlesFieldErrors, RequiresPermission;

    #[Locked]
    public string $journalId = '';

    /** This request's read of the journal (not kept between requests). */
    private ?Journal $journal = null;

    public function mount(Journal $journal): void
    {
        $this->requirePermission(Index::PERMISSION);
        $this->journalId = $journal->id;
    }

    /** Opens the Reverse dialog, to whoever may reverse this journal. */
    public function askReverse(): void
    {
        abort_unless($this->mayReverse($this->journal()), 403);
        $this->ask('reverse', $this->journalId);
    }

    /** The dialog's confirm: reverses the journal with the reason typed, then opens the reversal. */
    public function confirmReverse(): void
    {
        abort_unless($this->mayReverse($this->journal()), 403);
        $journalId = $this->asked('reverse');
        if ($journalId === null) {
            return;
        }

        $reversal = $this->handleFieldErrors(fn (): JournalRef => app(ReverseJournal::class)->handle($journalId, $this->reason));
        if ($reversal !== null) {
            $this->stopAsking();
            $this->finishSave(__('ledger.reverse.done', ['journal' => $reversal->journalNo]), 'ledger.journals.show', ['journal' => $reversal->id]);
        } elseif ($this->refusedField !== 'reason') {
            $this->closeKeepingErrors();
        }
    }

    public function render(): View
    {
        $this->requirePermission(Index::PERMISSION);
        $school = app(CurrentSchool::class)->require();
        $journal = $this->journal();
        $reverses = $journal->reverses_journal_id === null ? null : Journal::query()->find($journal->reverses_journal_id, ['id', 'journal_no']);
        $reversedBy = Journal::query()->where('reverses_journal_id', $journal->id)->first(['id', 'journal_no']);
        $partyNames = LedgerText::partyNames($journal->lines->map(fn (JournalLine $line): ?PartyRef => $line->party()));
        $postedBy = $journal->posted_by_user_id === null ? null : User::query()->whereKey($journal->posted_by_user_id)->value('display_name');

        return view('ledger::livewire.journals.show', [
            'journal' => $journal,
            'debits' => Money::sum($journal->lines->map(fn (JournalLine $line): Money => $line->debit_amount)),
            'credits' => Money::sum($journal->lines->map(fn (JournalLine $line): Money => $line->credit_amount)),
            'kind' => LedgerText::kind($journal->kind),
            'source' => LedgerText::source($journal->source_type),
            'date' => LedgerText::day($journal->entry_date),
            'postedAt' => $journal->posted_at->setTimezone($school->timezone)->format('j M Y, H:i'),
            'postedBy' => is_string($postedBy) ? $postedBy : null,
            'sourceLink' => app(SourceLinks::class)->for($journal->source_type, $journal->source_id),
            'partyNames' => $partyNames,
            'reverses' => $reverses,
            'reversedBy' => $reversedBy,
            'mayReverse' => $reversedBy === null && $this->mayReverse($journal),
            'school' => $school,
        ])->title($journal->journal_no);
    }

    /** The journal this page shows, with its lines and their accounts. */
    private function journal(): Journal
    {
        return $this->journal ??= Journal::query()->with('lines.account')->findOrFail($this->journalId);
    }

    /**
     * Whether the viewer may reverse $journal here: a manual one or the opening one, by ledger.journal.post, or by ledger.control.override
     * alone when a line is on a control account (ReverseJournal checks it again, and that it is not reversed yet).
     */
    private function mayReverse(Journal $journal): bool
    {
        if ($journal->kind !== JournalKind::Manual && ! ReverseJournal::isOpening($journal)) {
            return false;
        }
        // The opening journal only while the switch-over month is open (review 5c).
        if (ReverseJournal::isOpening($journal) && app(OpeningMonth::class)->isLocked()) {
            return false;
        }

        return ReverseJournal::overridesControl($journal) ? $this->may(LedgerPermission::CONTROL_OVERRIDE) : $this->may(LedgerPermission::JOURNAL_POST);
    }
}
