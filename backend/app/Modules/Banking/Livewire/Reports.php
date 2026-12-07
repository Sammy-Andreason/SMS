<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire;

use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Reports\BankingReport;
use App\Modules\Banking\Support\BankingAccounts;
use App\Platform\Reporting\Contracts\Report;
use App\Platform\Reporting\ReportOutput;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\WithExport;
use App\Platform\Ui\Table\WithPages;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use LogicException;

/**
 * `/banking/reports` (design 7.2, 8.1; plan F4, D52): the banking reports, and the one chosen (`?report=`) on screen
 * with its params (a bank, a day: browser choices, which each Report checks again) and Export (Excel, PDF; WithExport,
 * audited), as the payables reports' screen. Read only: nothing here writes. banking.report.view (D33: never a
 * facilitator; support reads and exports).
 */
#[Layout('ui::layouts.school')]
class Reports extends Component
{
    use RequiresPermission, WithExport, WithPages;

    public const int PER_PAGE = 50;

    /** @var array<string, string>|null this request's banks (banks()); not a Livewire property */
    private ?array $banks = null;

    #[Url]
    public string $report = '';

    #[Url]
    public string $account = '';

    #[Url]
    public string $as_of = '';

    public function mount(): void
    {
        $this->requirePermission(BankingPermission::REPORT_VIEW);
        abort_unless($this->report === '' || in_array($this->report, BankingReport::KEYS, true), 404);
    }

    protected function report(): Report
    {
        return $this->chosen() ?? abort(404);
    }

    private function chosen(): ?Report
    {
        return in_array($this->report, BankingReport::KEYS, true) ? app(ReportRegistry::class)->get($this->report) : null;
    }

    /**
     * The chosen report's params, every default filled in (BankingReport::resolve; the Report checks each again).
     *
     * @return array<string, string>
     */
    protected function reportParams(): array
    {
        return BankingReport::resolve($this->report, ['account' => $this->account, 'as_of' => $this->as_of], $this->banks());
    }

    /**
     * The live banks, read once per request.
     *
     * @return array<string, string>
     */
    private function banks(): array
    {
        return $this->banks ??= app(BankingAccounts::class)->banks();
    }

    public function render(): View
    {
        $this->requirePermission(BankingPermission::REPORT_VIEW);
        $this->page = max(1, $this->page);
        $chosen = $this->chosen();
        $params = $chosen === null ? [] : $this->reportParams();
        // What the screen shows is what was resolved: a default, or a value the report could not read, is written back.
        foreach ($params as $param => $value) {
            match ($param) {
                'account' => $this->account = $value,
                'as_of' => $this->as_of = $value,
                default => throw new LogicException("BankingReport::resolve() gave [{$param}], which the screen does not hold."),
            };
        }
        $rows = [];
        $more = false;
        if ($chosen !== null) {
            [$rows, $more] = ReportOutput::snapshot(fn (): array => $this->pageOf($chosen->rows($params), self::PER_PAGE));
        }

        $reports = [];
        foreach (BankingReport::KEYS as $key) {
            $reports[$key] = app(ReportRegistry::class)->get($key)->title();
        }

        return view('banking::livewire.reports', [
            'school' => app(CurrentSchool::class)->require(),
            'reports' => $reports,
            'chosen' => $chosen,
            'params' => BankingReport::PARAMS[$this->report] ?? [],
            'banks' => $this->banks(),
            'period' => $chosen?->period($params),
            'columns' => $chosen?->columns() ?? [],
            'rows' => $rows,
            'more' => $more,
            'export' => $chosen === null ? null : $this->exportState(),
        ])->title(__($chosen?->title() ?? 'banking.reports.title'));
    }
}
