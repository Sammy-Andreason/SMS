<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire\Journals;

use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Support\LedgerText;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\PartyLabels;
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
 */
#[Layout('ui::layouts.school')]
class Show extends Component
{
    use RequiresPermission;

    #[Locked]
    public string $journalId = '';

    public function mount(Journal $journal): void
    {
        $this->requirePermission(Index::PERMISSION);
        $this->journalId = $journal->id;
    }

    public function render(): View
    {
        $this->requirePermission(Index::PERMISSION);
        $school = app(CurrentSchool::class)->require();
        $journal = Journal::query()->with('lines.account')->findOrFail($this->journalId);
        $reverses = $journal->reverses_journal_id === null ? null : Journal::query()->find($journal->reverses_journal_id, ['id', 'journal_no']);
        $reversedBy = Journal::query()->where('reverses_journal_id', $journal->id)->first(['id', 'journal_no']);
        $parties = [];
        foreach ($journal->lines as $line) {
            if ($line->party_kind !== null && $line->party_id !== null) {
                $parties[$line->party_kind->value][] = $line->party_id;
            }
        }
        $partyNames = [];
        foreach ($parties as $kind => $ids) {
            $partyNames += app(PartyLabels::class)->for($kind, $ids);
        }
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
            'school' => $school,
        ])->title($journal->journal_no);
    }
}
