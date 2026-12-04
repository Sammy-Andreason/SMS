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
use App\Platform\Ui\Table\WithPages;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/books/ledger` (design 7.2): the general ledger of one account (`account`) over a range (`from`, `to`; this month
 * to today by default): the opening balance, each line with its running balance (one against the account's normal
 * side in brackets), each opening its journal, then the closing balance; a page of PER_PAGE lines at a time. A
 * control account is listed by party, each by name (PartyLabels), with its balance as of `to`, the parties adding
 * up to the account, each opening its own ledger (`party`). The rows are the GeneralLedger report's, so the screen and the export agree; longer than a
 * month, the export is a queued run. Read only. ledger.report.view.
 */
#[Layout('ui::layouts.school')]
class GeneralLedger extends Component
{
    use RequiresPermission, WithExport, WithPages;

    public const int PER_PAGE = 100;

    #[Url]
    public string $account = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $party = '';

    public function mount(): void
    {
        $this->requirePermission(LedgerReport::PERMISSION);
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
        // Resolved once: what the screen shows is what the report reads, and a value it could not read is written
        // back as its default.
        $chosen = GeneralLedgerReport::chosen($this->reportParams());
        $to = $chosen['to'] ?? GeneralLedgerReport::to(['to' => $this->to]);
        $this->account = $chosen['account']->id ?? '';
        $this->party = $chosen['party']->id ?? '';
        $this->to = $to->toDateString();
        $this->from = ($chosen['from'] ?? GeneralLedgerReport::from(['from' => $this->from], $to))->toDateString();

        $rows = [];
        $more = false;
        $parties = null;
        $partyNames = [];
        $kind = $chosen['account']->party_kind ?? null;
        if ($chosen !== null) {
            [$rows, $more] = ReportOutput::snapshot(fn (): array => $this->pageOf(GeneralLedgerReport::rowsOf($chosen), self::PER_PAGE));
            if ($kind !== null && $chosen['party'] === null) {
                $parties = BalanceReads::parties($chosen['account'], $to);
            }
            $partyIds = [...array_map(strval(...), array_keys($parties ?? [])), ...($this->party === '' ? [] : [$this->party])];
            $partyNames = $kind === null || $partyIds === [] ? [] : app(PartyLabels::class)->for($kind->value, $partyIds);
        }

        return view('ledger::livewire.general-ledger', [
            'school' => app(CurrentSchool::class)->require(),
            'accounts' => ChartReads::postableLabels(),
            'chosen' => $chosen,
            'period' => $chosen === null ? '' : GeneralLedgerReport::periodOf($chosen),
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
}
