<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire;

use App\Modules\Ledger\Livewire\Journals\Index as Journals;
use App\Modules\Ledger\Queries\BalanceReads;
use App\Modules\Ledger\Queries\ChartReads;
use App\Modules\Ledger\Reports\GeneralLedger as GeneralLedgerReport;
use App\Modules\Ledger\Reports\LedgerReport;
use App\Platform\Money\Money;
use App\Platform\Reporting\Contracts\Report;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportOutput;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\PartyLabels;
use App\Platform\Ui\Table\WithExport;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/books/ledger` (design 7.2): the general ledger of one account (`account`) over a range (`from`, `to`; this month
 * to today by default): the opening balance, each line with its running balance (one against the account's normal
 * side in brackets), each opening its journal, then the closing balance; a page of PER_PAGE lines at a time. A
 * control account is listed by party, each by name (PartyLabels; its balances as of `to`, adding up to the account), each party opening its
 * own ledger (`party`). The rows are the GeneralLedger report's, so the screen and the export agree; longer than a
 * month, the export is a queued run. Read only. ledger.report.view.
 */
#[Layout('ui::layouts.school')]
class GeneralLedger extends Component
{
    use RequiresPermission, WithExport;

    public const int PER_PAGE = 100;

    #[Url]
    public string $account = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $party = '';

    #[Url]
    public int $page = 1;

    public function mount(): void
    {
        $this->requirePermission(LedgerReport::PERMISSION);
    }

    public function updated(string $property): void
    {
        if ($property !== 'page') {
            $this->page = 1;
        }
    }

    public function nextPage(): void
    {
        $this->page++;
    }

    public function previousPage(): void
    {
        $this->page = max(1, $this->page - 1);
    }

    protected function report(): Report
    {
        return app(ReportRegistry::class)->get(GeneralLedgerReport::KEY);
    }

    /** @return array<string, string> */
    protected function reportParams(): array
    {
        return ['account' => $this->account, 'from' => $this->from, 'to' => $this->to, 'party' => $this->party];
    }

    /** @param  array<string, mixed>  $params */
    protected function exportIsHeavy(ReportFormat $format, array $params): bool
    {
        return GeneralLedgerReport::isHeavy($params);
    }

    public function render(): View
    {
        $this->page = max(1, $this->page);
        $chosen = GeneralLedgerReport::chosen($this->reportParams());
        // What the screen shows is what the report reads: a value it could not read is written back as its default.
        $this->account = $chosen['account']->id ?? '';
        $this->party = $chosen['party']->id ?? '';
        $to = GeneralLedgerReport::to(['to' => $this->to]);
        $this->to = $to->toDateString();
        $this->from = GeneralLedgerReport::from(['from' => $this->from], $to)->toDateString();

        $report = $this->report();
        $rows = [];
        $more = false;
        $parties = null;
        if ($chosen !== null) {
            [$rows, $more] = ReportOutput::snapshot(fn (): array => self::page($report->rows($this->reportParams()), $this->page));
            if ($chosen['account']->party_kind !== null && $chosen['party'] === null) {
                $parties = BalanceReads::parties($chosen['account']->id, $to);
            }
        }
        $kind = $chosen['account']->party_kind ?? null;
        $partyIds = [...array_keys($parties ?? []), ...($this->party === '' ? [] : [$this->party])];
        $partyNames = $kind === null || $partyIds === [] ? [] : app(PartyLabels::class)->for($kind->value, array_map(strval(...), $partyIds));
        $school = app(CurrentSchool::class)->require();

        return view('ledger::livewire.general-ledger', [
            'school' => $school,
            'accounts' => ChartReads::postableLabels(),
            'chosen' => $chosen,
            'period' => $report->period($this->reportParams()),
            'rows' => $rows,
            'more' => $more,
            'parties' => $parties,
            'partiesTotal' => $parties === null ? null : Money::sum($parties),
            'partyNames' => $partyNames,
            'control' => $kind !== null,
            'drills' => $this->may(Journals::PERMISSION),
            'export' => $chosen === null ? null : $this->exportState(),
        ])->title(__('ledger.general.title'));
    }

    /**
     * Page $page of $rows, and whether more follow: the rows are a stream, so the ones before the page are read and
     * passed over (the running balance needs them), and the read stops one row after it.
     *
     * @template TRow
     *
     * @param  iterable<TRow>  $rows
     * @return array{list<TRow>, bool}
     */
    private static function page(iterable $rows, int $page): array
    {
        $skip = ($page - 1) * self::PER_PAGE;
        $kept = [];
        foreach ($rows as $row) {
            if ($skip-- > 0) {
                continue;
            }
            if (count($kept) === self::PER_PAGE) {
                return [$kept, true];
            }
            $kept[] = $row;
        }

        return [$kept, false];
    }
}
