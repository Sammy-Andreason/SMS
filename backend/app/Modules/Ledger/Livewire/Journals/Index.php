<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire\Journals;

use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Queries\ChartReads;
use App\Modules\Ledger\Queries\JournalReads;
use App\Modules\Ledger\Reports\JournalRegister;
use App\Modules\Ledger\Support\LedgerText;
use App\Modules\Ledger\Support\VerifyStatus;
use App\Platform\Http\FieldInput;
use App\Platform\Reporting\Contracts\Report;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\JoinedSort;
use App\Platform\Ui\Table\SelectFilter;
use App\Platform\Ui\Table\WithDataTable;
use App\Platform\Ui\Table\WithExport;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/books/journals` (design 7.2): every posted journal, newest first (by date, then the number the counter gave), with its number (opening the journal), date,
 * kind, source and total; filtered by date (from, to), kind, source and account, and searched by number. Above it,
 * the nightly check's result: a failure as a banner (VerifyStatus). Export gives the journal register of a financial
 * year (`year`; a queued run). Read only. ledger.journal.view.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable, WithExport;

    public const string PERMISSION = 'ledger.journal.view';

    /** The first entry date shown, Y-m-d; anything else filters nothing. */
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** The financial year whose register Export gives. */
    #[Url]
    public string $year = '';

    /** @var list<string>|null this request's financial years, by name */
    private ?array $years = null;

    /** @var array<string, string>|null this request's source types, in words */
    private ?array $sources = null;

    public function mount(): void
    {
        $this->requirePermission(self::PERMISSION);
    }

    /** @return Builder<Journal> */
    protected function query(): Builder
    {
        $query = Journal::query();
        if (FieldInput::isDate($this->from)) {
            $query->where('entry_date', '>=', $this->from);
        }
        if (FieldInput::isDate($this->to)) {
            $query->where('entry_date', '<=', $this->to);
        }

        return $query;
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();

        return [
            Column::make('journal_no', 'ledger.journals.number')->sortable()->searchable()
                ->link(fn (Journal $row): string => route('ledger.journals.show', ['school' => $school, 'journal' => $row])),
            // By date, then by number as the counter gave it (journal_seq), never the formatted number (review minor 2).
            Column::date('entry_date', 'ledger.general.date')
                ->sortable(JoinedSort::make('entry_day', fn (): Builder => Journal::query(), 'journals.id', 'id', 'journals', 'entry_date')->then('journal_seq')),
            Column::make('kind', 'ledger.journals.kind')->format(fn (Journal $row): string => LedgerText::kind($row->kind)),
            Column::make('source_type', 'ledger.journals.source')->format(fn (Journal $row): string => LedgerText::source($row->source_type)),
            Column::make('description', 'ledger.general.description'),
            Column::make('total_amount', 'ledger.journals.total')->format(fn (Journal $row): string => $row->total_amount->format()),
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
        return [
            SelectFilter::make('kind', 'ledger.journals.kind', fn (): array => self::kinds(), fn (Builder $query, string $value) => $query->where('kind', $value))->literalLabels(),
            SelectFilter::make('source', 'ledger.journals.source', fn (): array => $this->sources(), fn (Builder $query, string $value) => $query->where('source_type', $value))->literalLabels(),
            SelectFilter::make('account', 'ledger.journals.account', fn (): array => ChartReads::postableLabels(),
                fn (Builder $query, string $value) => $query->whereHas('lines', fn (Builder $lines) => $lines->where('account_id', $value)))->literalLabels(),
        ];
    }

    protected function report(): Report
    {
        return app(ReportRegistry::class)->get(JournalRegister::KEY);
    }

    /** @return array<string, string> */
    protected function reportParams(): array
    {
        return ['year' => (string) JournalRegister::year(['year' => $this->year], $this->years())];
    }

    /**
     * A year's register is always made by a queued run.
     *
     * @param  array<string, mixed>  $params
     */
    protected function exportIsHeavy(ReportFormat $format, array $params): bool
    {
        return true;
    }

    public function render(): View
    {
        $this->year = (string) JournalRegister::year(['year' => $this->year], $this->years());
        $verify = VerifyStatus::latest();
        $checkedOn = $verify === null ? null : LedgerText::day($verify['at']->setTimezone(app(CurrentSchool::class)->require()->timezone));

        return view('ledger::livewire.journals.index', [
            'table' => $this->table(),
            'export' => $this->exportState(),
            'years' => $this->years(),
            'failedOn' => $verify !== null && ! $verify['passed'] ? $checkedOn : null,
            'passedOn' => $verify !== null && $verify['passed'] ? $checkedOn : null,
        ])->title(__('ledger.journals.title'));
    }

    /** @return array<string, string> each kind, by value, in words */
    private static function kinds(): array
    {
        $kinds = [];
        foreach (JournalKind::cases() as $kind) {
            $kinds[$kind->value] = LedgerText::kind($kind);
        }

        return $kinds;
    }

    /** @return list<string> */
    private function years(): array
    {
        return $this->years ??= JournalReads::years();
    }

    /** @return array<string, string> each source type the school's journals have, in words */
    private function sources(): array
    {
        if ($this->sources === null) {
            $this->sources = [];
            foreach (JournalReads::sourceTypes() as $type) {
                $this->sources[$type] = LedgerText::source($type);
            }
        }

        return $this->sources;
    }
}
