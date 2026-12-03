<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Queries\FeeCollections;
use App\Modules\Fees\Queries\ReceiptRegister as Register;
use App\Modules\Fees\Reports\FeeReports;
use App\Platform\Money\Money;
use App\Platform\Reporting\Contracts\Report;
use App\Platform\Reporting\ReportFormat;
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
 * `/fees/reports` (design 7.3, 8.1; C14): the fee reports, and the one chosen (`?report=`) on screen with its params
 * (a day, a range, a grouping, a financial year: browser choices, which each Report checks again) and Export (Excel,
 * PDF; WithExport, audited). Read only: nothing here writes. fees.report.view (D33: never a facilitator; support
 * reads and exports).
 *
 * Ruling (carry 8, bounded reads): a report's rows are drawn in the kit's table look, a page of PER_PAGE at a time.
 * A report's rows are read as a stream (each listing report reads its rows in chunks with a limit), so a page reads
 * no more than the rows up to it and the next one; the summaries (a few grouped statements) come first. Its columns
 * are the Report's, so the screen and the export always agree. A year's receipt register is a heavy export
 * (report_runs).
 */
#[Layout('ui::layouts.school')]
class Reports extends Component
{
    use RequiresPermission, WithExport;

    public const int PER_PAGE = 50;

    #[Url]
    public string $report = '';

    #[Url]
    public string $day = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $by = '';

    #[Url]
    public string $year = '';

    #[Url]
    public int $page = 1;

    public function mount(): void
    {
        $this->requirePermission(FeesPermission::REPORT_VIEW);
        abort_unless($this->report === '' || in_array($this->report, FeeReports::KEYS, true), 404);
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
        return $this->chosen() ?? abort(404);
    }

    /** The report chosen, or none (mount refused an unknown key; simplify #13). */
    private function chosen(): ?Report
    {
        return in_array($this->report, FeeReports::KEYS, true) ? app(ReportRegistry::class)->get($this->report) : null;
    }

    /**
     * The chosen report's params, every default filled in (FeeReports::resolve: the Report checks each again), so an
     * export says its period in the audit and a queued run reads what the screen showed.
     *
     * @return array<string, string>
     */
    protected function reportParams(): array
    {
        return FeeReports::resolve($this->report, ['day' => $this->day, 'from' => $this->from, 'to' => $this->to, 'by' => $this->by, 'year' => $this->year]);
    }

    /**
     * A year's register, and any range longer than a year (review M8), is made by a queued run (report_runs), never
     * in the request.
     *
     * @param  array<string, mixed>  $params
     */
    protected function exportIsHeavy(ReportFormat $format, array $params): bool
    {
        return $this->report === FeeReports::RECEIPT_REGISTER || FeeReports::longerThanAYear($params);
    }

    public function render(): View
    {
        $this->page = max(1, $this->page);
        $chosen = $this->chosen();
        $params = $chosen === null ? [] : $this->reportParams();
        // What the screen shows is what was resolved: a default, or a value the report could not read, is written back.
        foreach ($params as $param => $value) {
            match ($param) {
                'day' => $this->day = $value,
                'from' => $this->from = $value,
                'to' => $this->to = $value,
                'by' => $this->by = $value,
                'year' => $this->year = $value,
                default => throw new LogicException("FeeReports::resolve() gave [{$param}], which the screen does not hold."),
            };
        }
        // A range longer than a year is not drawn on screen (review M0): it is exported, as a queued run.
        $tooLong = FeeReports::longerThanAYear($params);
        $rows = [];
        $more = false;
        if ($chosen !== null && ! $tooLong) {
            // One snapshot, so a page's summaries and rows agree (review M6).
            [$rows, $more] = ReportOutput::snapshot(fn (): array => self::page($chosen, $params, $this->page));
        }

        $reports = [];
        foreach (FeeReports::KEYS as $key) {
            $reports[$key] = app(ReportRegistry::class)->get($key)->title();
        }

        return view('fees::livewire.reports', [
            'school' => app(CurrentSchool::class)->require(),
            'reports' => $reports,
            'chosen' => $chosen,
            'params' => FeeReports::PARAMS[$this->report] ?? [],
            'period' => $chosen?->period($params),
            'columns' => $chosen?->columns() ?? [],
            'rows' => $rows,
            'more' => $more,
            'tooLong' => $tooLong,
            'groupings' => array_combine(FeeCollections::BY, array_map(fn (string $by): string => (string) __('fees.reports.by.'.$by), FeeCollections::BY)),
            'years' => $this->report === FeeReports::RECEIPT_REGISTER ? Register::years() : [],
            'export' => $chosen === null ? null : $this->exportState(),
        ])->title(__($chosen?->title() ?? 'fees.reports.title'));
    }

    /**
     * Page $page of $report's rows, and whether more follow: the rows are a stream, so the ones before the page are
     * read and passed over, and the read stops one row after it.
     *
     * @param  array<string, string>  $params
     * @return array{list<array<string, scalar|Money|null>>, bool}
     */
    private static function page(Report $report, array $params, int $page): array
    {
        $skip = ($page - 1) * self::PER_PAGE;
        $rows = [];
        foreach ($report->rows($params) as $row) {
            if ($skip-- > 0) {
                continue;
            }
            if (count($rows) === self::PER_PAGE) {
                return [$rows, true];
            }
            $rows[] = $row;
        }

        return [$rows, false];
    }
}
