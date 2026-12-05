<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire\JournalDrafts;

use App\Modules\Ledger\JournalDraftStatus;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\JournalDraft;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\SelectFilter;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/books/manual-journals` (design 7.2; D42): every manual journal draft, newest date first, with its status and a
 * filter by status; each opens on its own page (editable while a draft, read only after). New opens a blank one.
 * ledger.journal.post: the accountant's.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    public function mount(): void
    {
        $this->requirePermission(LedgerPermission::JOURNAL_POST);
    }

    /** @return Builder<JournalDraft> */
    protected function query(): Builder
    {
        return JournalDraft::query();
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();

        return [
            Column::date('entry_date', 'ledger.general.date')->sortable(),
            Column::make('description', 'ledger.manual.description')->searchable()
                ->link(fn (JournalDraft $row): string => route('ledger.manual.edit', ['school' => $school, 'draft' => $row])),
            Column::make('total_amount', 'ledger.manual.amount')->format(fn (JournalDraft $row): string => $row->total_amount->format()),
            Column::make('status', 'ledger.manual.status')
                ->format(fn (JournalDraft $row): string => (string) __('ledger.manual.status.'.$row->status->value))
                ->badge(fn (JournalDraft $row): string => match ($row->status) {
                    JournalDraftStatus::Posted, JournalDraftStatus::Approved => 'good',
                    JournalDraftStatus::Draft, JournalDraftStatus::Submitted => 'warn',
                    JournalDraftStatus::Rejected, JournalDraftStatus::Discarded => 'mute',
                }),
        ];
    }

    /** @return array{string, 'asc'|'desc'} */
    protected function defaultSort(): array
    {
        return ['entry_date', 'desc'];
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        $options = [];
        foreach (JournalDraftStatus::cases() as $status) {
            $options[$status->value] = 'ledger.manual.status.'.$status->value;
        }

        return [
            SelectFilter::make('status', 'ledger.manual.status', fn (): array => $options, fn (Builder $query, string $value) => $query->where('status', $value)),
        ];
    }

    public function render(): View
    {
        $this->requirePermission(LedgerPermission::JOURNAL_POST);

        return view('ui::livewire.table-screen', [
            'eyebrow' => 'ledger.books.eyebrow',
            'title' => 'ledger.manual.title',
            'subtitle' => 'ledger.manual.intro',
            'table' => $this->table(),
            'addUrl' => $this->addUrlFor(LedgerPermission::JOURNAL_POST, 'ledger.manual.create'),
            'addLabel' => 'ledger.manual.new',
        ])->title(__('ledger.manual.title'));
    }
}
