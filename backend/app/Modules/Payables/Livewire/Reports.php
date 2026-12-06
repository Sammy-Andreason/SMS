<?php

declare(strict_types=1);

namespace App\Modules\Payables\Livewire;

use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Reports\PayablesReport;
use App\Modules\Payables\Support\PaymentAccounts;
use App\Platform\Money\Money;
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
 * `/payables/reports` (design 7.2, 8.1; plan E5): the payables reports, and the one chosen (`?report=`) on screen with
 * its params (a range, a float: browser choices, which each Report checks again) and Export (Excel, PDF; WithExport,
 * audited), as the fee reports' screen. A bill's row links to the bill's page and a voucher's to its page (both on
 * payables.report.view); a voided voucher is struck through. Read only: nothing here writes. payables.report.view
 * (D33: never a facilitator; support reads and exports).
 */
#[Layout('ui::layouts.school')]
class Reports extends Component
{
    use RequiresPermission, WithExport, WithPages;

    public const int PER_PAGE = 50;

    /** @var array<string, string>|null this request's floats (floats()); not a Livewire property */
    private ?array $floats = null;

    #[Url]
    public string $report = '';

    #[Url]
    public string $account = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    public function mount(): void
    {
        $this->requirePermission(PayablesPermission::REPORT_VIEW);
        abort_unless($this->report === '' || in_array($this->report, PayablesReport::KEYS, true), 404);
    }

    protected function report(): Report
    {
        return $this->chosen() ?? abort(404);
    }

    private function chosen(): ?Report
    {
        return in_array($this->report, PayablesReport::KEYS, true) ? app(ReportRegistry::class)->get($this->report) : null;
    }

    /**
     * The chosen report's params, every default filled in (PayablesReport::resolve; the Report checks each again).
     *
     * @return array<string, string>
     */
    protected function reportParams(): array
    {
        return PayablesReport::resolve($this->report, ['account' => $this->account, 'from' => $this->from, 'to' => $this->to], $this->floats());
    }

    /**
     * The live petty cash floats, read once per request and only for a report that takes one.
     *
     * @return array<string, string>
     */
    private function floats(): array
    {
        return $this->floats ??= in_array('account', PayablesReport::PARAMS[$this->report] ?? [], true) ? app(PaymentAccounts::class)->pettyCash() : [];
    }

    public function render(): View
    {
        $this->requirePermission(PayablesPermission::REPORT_VIEW);
        $this->page = max(1, $this->page);
        $chosen = $this->chosen();
        $params = $chosen === null ? [] : $this->reportParams();
        // What the screen shows is what was resolved: a default, or a value the report could not read, is written back.
        foreach ($params as $param => $value) {
            match ($param) {
                'account' => $this->account = $value,
                'from' => $this->from = $value,
                'to' => $this->to = $value,
                default => throw new LogicException("PayablesReport::resolve() gave [{$param}], which the screen does not hold."),
            };
        }
        $rows = [];
        $more = false;
        if ($chosen !== null) {
            [$rows, $more] = ReportOutput::snapshot(fn (): array => $this->pageOf($chosen->rows($params), self::PER_PAGE));
        }

        $school = app(CurrentSchool::class)->require();
        $reports = [];
        foreach (PayablesReport::KEYS as $key) {
            $reports[$key] = app(ReportRegistry::class)->get($key)->title();
        }

        return view('payables::livewire.reports', [
            'school' => $school,
            'reports' => $reports,
            'chosen' => $chosen,
            'params' => PayablesReport::PARAMS[$this->report] ?? [],
            'floats' => $this->floats(),
            'period' => $chosen?->period($params),
            'columns' => $chosen?->columns() ?? [],
            'rows' => $rows,
            'links' => array_map(fn (array $row): ?array => self::link($row, $school->slug), $rows),
            'more' => $more,
            'export' => $chosen === null ? null : $this->exportState(),
        ])->title(__($chosen?->title() ?? 'payables.reports.title'));
    }

    /**
     * The cell of $row that links to its document's page, and where: a bill's number to the bill, a voucher's number to
     * the voucher.
     *
     * @param  array<string, scalar|Money|null>  $row
     * @return array{column: string, url: string}|null
     */
    private static function link(array $row, string $school): ?array
    {
        $bill = $row['bill_id'] ?? null;
        $voucher = $row['voucher_id'] ?? null;

        return match (true) {
            is_string($bill) => ['column' => 'number', 'url' => route('payables.bills.show', ['school' => $school, 'bill' => $bill])],
            is_string($voucher) => ['column' => 'voucher_no', 'url' => route('payables.petty_cash.show', ['school' => $school, 'voucher' => $voucher])],
            default => null,
        };
    }
}
