<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire;

use App\Modules\Ledger\Reports\IncomeAndExpenditure;
use App\Modules\Ledger\Reports\LedgerReport;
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
use LogicException;

/**
 * `/books/reports` (design 7.2, 8.1; plan G1): the Ledger's financial statements, and the one chosen (`?report=`) on
 * screen with its params (a range and a comparison, or a day: browser choices, which each Report checks again) and
 * Export (Excel, PDF; WithExport, audited), as the payables reports' screen. A statement is shown whole, never a page
 * at a time, so its totals sit with their accounts; its headings and totals are styled by `row_kind`. Read only:
 * nothing here writes. ledger.report.view (D33: never a facilitator; support reads and exports).
 */
#[Layout('ui::layouts.school')]
class Reports extends Component
{
    use RequiresPermission, WithExport;

    #[Url]
    public string $report = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $compare = '';

    #[Url]
    public string $as_of = '';

    public function mount(): void
    {
        $this->requirePermission(LedgerReport::PERMISSION);
        abort_unless($this->report === '' || in_array($this->report, LedgerReport::STATEMENTS, true), 404);
    }

    protected function report(): Report
    {
        return $this->chosen() ?? abort(404);
    }

    private function chosen(): ?Report
    {
        return in_array($this->report, LedgerReport::STATEMENTS, true) ? app(ReportRegistry::class)->get($this->report) : null;
    }

    /**
     * The chosen statement's params, every default filled in (LedgerReport::resolve; the Report checks each again).
     *
     * @return array<string, string>
     */
    protected function reportParams(): array
    {
        return LedgerReport::resolve($this->report, ['from' => $this->from, 'to' => $this->to, 'compare' => $this->compare, 'as_of' => $this->as_of]);
    }

    public function render(): View
    {
        $this->requirePermission(LedgerReport::PERMISSION);
        $chosen = $this->chosen();
        $params = $chosen === null ? [] : $this->reportParams();
        // What the screen shows is what was resolved: a default, or a value the report could not read, is written back.
        foreach ($params as $param => $value) {
            match ($param) {
                'from' => $this->from = $value,
                'to' => $this->to = $value,
                'compare' => $this->compare = $value,
                'as_of' => $this->as_of = $value,
                default => throw new LogicException("LedgerReport::resolve() gave [{$param}], which the screen does not hold."),
            };
        }
        $rows = $chosen === null ? [] : ReportOutput::snapshot(fn (): array => iterator_to_array($chosen->rows($params), false));

        $reports = [];
        foreach (LedgerReport::STATEMENTS as $key) {
            $reports[$key] = app(ReportRegistry::class)->get($key)->title();
        }

        return view('ledger::livewire.reports', [
            'school' => app(CurrentSchool::class)->require(),
            'reports' => $reports,
            'chosen' => $chosen,
            'params' => LedgerReport::PARAMS[$this->report] ?? [],
            'compares' => array_combine(IncomeAndExpenditure::COMPARE, array_map(fn (string $compare): string => match ($compare) {
                'previous_period' => __('ledger.reports.compare.previous_period'),
                'previous_year' => __('ledger.reports.compare.previous_year'),
                default => __('ledger.reports.compare.none'),
            }, IncomeAndExpenditure::COMPARE)),
            'period' => $chosen?->period($params),
            'columns' => $chosen?->columns() ?? [],
            'rows' => $rows,
            'export' => $chosen === null ? null : $this->exportState(),
        ])->title(__($chosen?->title() ?? 'ledger.reports.title'));
    }
}
