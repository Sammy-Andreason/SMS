<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Documents;

use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Reports\BalanceSheet;
use App\Modules\Ledger\Reports\CashFlowStatement;
use App\Modules\Ledger\Reports\IncomeAndExpenditure;
use App\Modules\Ledger\Reports\TrialBalance;
use App\Modules\Ledger\Support\LedgerText;
use App\Platform\Authorization\AccessContext;
use App\Platform\Reporting\PdfRenderer;
use App\Platform\Reporting\ReportOutput;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Settings\SchoolModules;

/**
 * The month-end pack (design 8.1, D52; plan G5, M14): one PDF for the board and the auditor of a month's reports, each
 * the registered report (ReportRegistry, by key: Ledger names no other module's class) at the month's params, read in
 * one snapshot, after a contents page:
 * - the trial balance as of the month's last day (balances, `from` empty);
 * - income and expenditure for the month, with no comparison;
 * - the balance sheet as of the last day;
 * - the cash flow for the month;
 * - each bank's reconciliation statement as of the last day (`banking.reconciliation_statement`, one per bank account
 *   of MoneyAccounts::list(Bank), each with `account` and `as_of`): the live figures as of that day, never a stored
 *   reconciliation's (Phase F review minor 5);
 * - the fees outstanding as of the last day (`fees.outstanding_as_of`).
 * A report whose module is off in the school, or whose permission $access lacks, is left out and named on the
 * contents page with the reason.
 */
final readonly class MonthEndPack
{
    public const string VIEW = 'ledger::pdf.month-end-pack';

    /**
     * The registry keys of two other modules' reports, written out again here: the Ledger may not import Banking's or
     * Fees' report classes (module boundary). They must match Banking's reconciliation statement and Fees'
     * FeeReports::OUTSTANDING_AS_OF; MonthEndPackTest uses these constants, so a renamed key fails there.
     */
    public const string RECONCILIATION = 'banking.reconciliation_statement';

    public const string OUTSTANDING = 'fees.outstanding_as_of';

    public function __construct(
        private ReportRegistry $reports,
        private ReportOutput $output,
        private PdfRenderer $pdf,
        private SchoolModules $modules,
        private MoneyAccounts $money,
    ) {}

    /**
     * The pack's reports for $month, in order, each with its params.
     *
     * @return list<array{key: string, params: array<string, string>}>
     */
    public function contents(FiscalPeriod $month): array
    {
        $from = $month->starts_on->toDateString();
        $to = $month->ends_on->toDateString();
        $contents = [
            ['key' => TrialBalance::KEY, 'params' => ['from' => '', 'to' => $to]],
            ['key' => IncomeAndExpenditure::KEY, 'params' => ['from' => $from, 'to' => $to, 'compare' => 'none']],
            ['key' => BalanceSheet::KEY, 'params' => ['as_of' => $to]],
            ['key' => CashFlowStatement::KEY, 'params' => ['from' => $from, 'to' => $to]],
        ];
        // One statement per bank; while Banking is off, one entry, named as left out.
        $banks = $this->isOn(self::RECONCILIATION) ? $this->money->list(MoneyKind::Bank) : [];
        foreach ($banks as $bank) {
            $contents[] = ['key' => self::RECONCILIATION, 'params' => ['account' => $bank->id, 'as_of' => $to]];
        }
        if ($banks === []) {
            $contents[] = ['key' => self::RECONCILIATION, 'params' => ['as_of' => $to]];
        }
        $contents[] = ['key' => self::OUTSTANDING, 'params' => ['day' => $to]];

        return $contents;
    }

    /**
     * Each of the pack's reports: its key, title and period, and its table (ReportOutput::table) or, when left out,
     * why (and no table). All read in one snapshot, so the reports agree with each other. With no $access, the contents
     * alone: no table is read, and only a module that is off leaves a report out.
     *
     * @return list<array{key: string, title: string, period: string, table: array{headers: list<array{string, bool}>, rows: list<list<array{string, bool}>>, kinds: array<int, string>, landscape: bool}|null, left_out: string|null}>
     */
    public function sections(FiscalPeriod $month, ?AccessContext $access): array
    {
        return ReportOutput::snapshot(function () use ($month, $access): array {
            $sections = [];
            foreach ($this->contents($month) as ['key' => $key, 'params' => $params]) {
                $report = $this->reports->get($key);
                $leftOut = match (true) {
                    ! $this->isOn($key) => (string) __('ledger.pack.left_out.module_off'),
                    $access !== null && ! $access->can($report->permission()) => (string) __('ledger.pack.left_out.permission'),
                    // A bank with no account to report on (Banking on, no bank in the chart).
                    $key === self::RECONCILIATION && ! isset($params['account']) => (string) __('ledger.pack.left_out.no_bank'),
                    default => null,
                };
                $sections[] = [
                    'key' => $key,
                    'title' => (string) __($report->title()),
                    'period' => $leftOut === null ? $report->period($params) : '',
                    'table' => $leftOut === null && $access !== null ? $this->output->table($report, $params) : null,
                    'left_out' => $leftOut,
                ];
            }

            return $sections;
        });
    }

    /** The pack as a PDF's bytes, printed by $printedBy (the signed-in user when null). */
    public function render(FiscalPeriod $month, AccessContext $access, ?string $printedBy = null): string
    {
        return $this->pdf->render(self::VIEW, [
            'title' => (string) __('ledger.pack.title'),
            'period' => LedgerText::month($month->starts_on),
            'printedBy' => $printedBy,
            'sections' => $this->sections($month, $access),
        ]);
    }

    /** Whether the module that registers $key (its first part, ReportRegistry's rule) is on in the school. */
    private function isOn(string $key): bool
    {
        return $this->reports->has($key) && $this->modules->isOn(strstr($key, '.', true) ?: $key);
    }
}
