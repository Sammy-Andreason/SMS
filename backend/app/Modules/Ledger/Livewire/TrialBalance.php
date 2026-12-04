<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire;

use App\Modules\Ledger\Reports\LedgerReport;
use App\Modules\Ledger\Reports\TrialBalance as TrialBalanceReport;
use App\Platform\Money\Money;
use App\Platform\Reporting\Contracts\Report;
use App\Platform\Reporting\ReportOutput;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\WithExport;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/books/trial-balance` (design 7.2): every account's balance as of a date (`mode` as_of, `to`; today by default),
 * or its movement for a period (`mode` period, `from` to `to`), on the side it stands, then the totals and "Balanced"
 * or the difference. Each row opens the account's general ledger over the same range (as of a date: that date's
 * month, whose opening balance carries everything before it). The rows are the TrialBalance report's, so the screen
 * and the export agree. Read only. ledger.report.view.
 */
#[Layout('ui::layouts.school')]
class TrialBalance extends Component
{
    use RequiresPermission, WithExport;

    public const array MODES = ['as_of', 'period'];

    #[Url]
    public string $mode = 'as_of';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    public function mount(): void
    {
        $this->requirePermission(LedgerReport::PERMISSION);
    }

    protected function report(): Report
    {
        return app(ReportRegistry::class)->get(TrialBalanceReport::KEY);
    }

    /** @return array<string, string> */
    protected function reportParams(): array
    {
        return ['from' => $this->mode === 'period' ? $this->from : '', 'to' => $this->to];
    }

    public function render(): View
    {
        $this->mode = in_array($this->mode, self::MODES, true) ? $this->mode : 'as_of';
        // What the screen shows is what the report reads: a date it could not read is written back as its default.
        $to = TrialBalanceReport::to(['to' => $this->to]);
        $this->to = $to->toDateString();
        $this->from = TrialBalanceReport::from(['from' => $this->from], $to)->toDateString();

        $report = $this->report();
        $rows = ReportOutput::snapshot(fn (): array => iterator_to_array($report->rows($this->reportParams()), false));
        $total = array_pop($rows);

        return view('ledger::livewire.trial-balance', [
            'school' => app(CurrentSchool::class)->require(),
            'period' => $report->period($this->reportParams()),
            'rows' => $rows,
            'total' => $total,
            'difference' => ($total['debit'] ?? null) instanceof Money && ($total['credit'] ?? null) instanceof Money
                ? $total['debit']->minusAllowingNegative($total['credit'])
                : Money::zero(),
            'export' => $this->exportState(),
        ])->title(__('ledger.trial.title'));
    }
}
