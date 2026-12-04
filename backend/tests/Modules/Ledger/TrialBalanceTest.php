<?php

declare(strict_types=1);

use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Livewire\TrialBalance as TrialBalanceScreen;
use App\Modules\Ledger\Queries\BalanceReads;
use App\Modules\Ledger\Reports\TrialBalance;
use App\Platform\Money\Money;
use App\Platform\Reporting\Actions\ExportReport;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Tests\Support\Postings;

/*
 * The trial balance (design 7.2, 8.1; plan Review Focus 7): every account's balance as of a date, or its movement
 * for a period, each on its normal side's column; the two columns always agree.
 */

beforeEach(function (): void {
    // feesBooksOf() switches over on 1 November 2026; December is open for postings.
    Carbon::setTestNow('2026-12-20 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** November's and December's postings of the trial balance tests: fees charged and paid, a bill, interest. */
function trialBalanceBooks(): void
{
    $pema = (string) Str::uuid7();
    Postings::post(Postings::charge($pema, 1400000, '2026-11-05'));
    Postings::post(Postings::request([Postings::line('1100', Side::Debit, 1000000), Postings::line('fees.receivable', Side::Credit, 1000000, $pema)], '2026-11-12'));
    Postings::post(Postings::request([Postings::line('5220', Side::Debit, 250000), Postings::line('1100', Side::Credit, 250000)], '2026-11-20'));
    Postings::post(Postings::request([Postings::line('1100', Side::Debit, 12345), Postings::line('4210', Side::Credit, 12345)], '2026-12-03'));
    Postings::post(Postings::request([Postings::line('5220', Side::Debit, 50000), Postings::line('1100', Side::Credit, 50000)], '2026-12-10'));
}

/**
 * The trial balance's rows by code: [debit, credit] in chhetrum.
 *
 * @return array<string, array{int, int}>
 */
function trialBalanceByCode(?string $from, string $to): array
{
    $rows = [];
    foreach (BalanceReads::trialBalance($from === null ? null : CarbonImmutable::parse($from), CarbonImmutable::parse($to)) as $row) {
        $rows[$row['code']] = [$row['debit']->chhetrum, $row['credit']->chhetrum];
    }

    return $rows;
}

it('the trial balance balances', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    trialBalanceBooks();

    // As of 30 November: each account's balance on the side it stands, by code; an account with nothing is left out.
    expect(trialBalanceByCode(null, '2026-11-30'))->toBe([
        '1100' => [750000, 0],
        '1200' => [400000, 0],
        '4010' => [0, 1400000],
        '5220' => [250000, 0],
    ]);

    $rows = BalanceReads::trialBalance(null, CarbonImmutable::parse('2026-12-31'));
    $debits = Money::sum(array_map(fn (array $row): Money => $row['debit'], $rows));
    $credits = Money::sum(array_map(fn (array $row): Money => $row['credit'], $rows));
    expect($debits->equals($credits))->toBeTrue()
        ->and($debits->chhetrum)->toBe(712345 + 400000 + 300000)
        ->and($rows[0])->toMatchArray(['code' => '1100', 'name' => 'Bank of Bhutan', 'type' => AccountType::Asset])
        ->and($rows[0]['account_id'])->toBe(LedgerChart::account('1100')->id);

    // The report ends with the totals, and the screen says the two sides agree; each row opens its general ledger.
    $report = app(ReportRegistry::class)->get(TrialBalance::KEY);
    $reportRows = iterator_to_array($report->rows(['to' => '2026-12-31']), false);
    expect(end($reportRows))->toMatchArray(['name' => __('ledger.trial.total'), 'debit' => $debits, 'credit' => $credits]);

    Livewire::withQueryParams(['to' => '2026-12-31'])->test(TrialBalanceScreen::class)
        ->assertOk()
        ->assertSeeInOrder(['1100', 'Bank of Bhutan', 'Nu. 7,123.45', '1200', 'Fees receivable', 'Nu. 4,000.00'])
        ->assertSee(__('ledger.trial.balanced'))
        ->assertSee(__('ledger.trial.total'))
        ->assertSee(route('ledger.general', ['school' => $a, 'account' => LedgerChart::account('5220')->id, 'from' => '2026-12-01', 'to' => '2026-12-31']));
});

it('a movement trial balance for a month leaves out earlier journals', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    trialBalanceBooks();

    // December's movement only: the interest and the second electricity bill.
    expect(trialBalanceByCode('2026-12-01', '2026-12-31'))->toBe([
        '1100' => [0, 37655],
        '4210' => [0, 12345],
        '5220' => [50000, 0],
    ]);

    // On screen, for the period; its rows open the general ledger over the same period.
    Livewire::withQueryParams(['mode' => 'period', 'from' => '2026-12-01', 'to' => '2026-12-31'])->test(TrialBalanceScreen::class)
        ->assertOk()
        ->assertSee('Nu. 376.55')
        ->assertDontSee('Fees receivable')
        ->assertSee(__('ledger.trial.balanced'))
        ->assertSee(__('ledger.trial.period_note'));

    // A date the screen cannot read is today's, never a 500.
    Livewire::withQueryParams(['mode' => 'period', 'from' => 'nonsense', 'to' => '2026-13-45'])->test(TrialBalanceScreen::class)
        ->assertOk()->assertSet('to', '2026-12-20');
});

it('exports the trial balance to Excel with numeric amounts', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    trialBalanceBooks();

    $report = app(ReportRegistry::class)->get(TrialBalance::KEY);
    $bytes = app(ExportReport::class)->now($report, ['to' => '2026-11-30'], ReportFormat::Xlsx);

    $path = (string) tempnam(sys_get_temp_dir(), 'trial-balance-');
    file_put_contents($path, $bytes);
    $rows = [];
    try {
        $reader = new Reader;
        $reader->open($path);
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = array_values($row->cells);
            }
            break;
        }
        $reader->close();
    } finally {
        @unlink($path);
    }

    $values = array_map(fn (array $cells): array => array_map(fn (Cell $cell): mixed => $cell->getValue(), $cells), $rows);
    expect($values[0])->toBe([__('ledger.books.code'), __('ledger.books.account'), __('ledger.books.type'), __('ledger.trial.debit'), __('ledger.trial.credit')])
        ->and($values[1][0])->toBe('1100')
        ->and($rows[1][3])->toBeInstanceOf(NumericCell::class)
        ->and($values[1][3])->toEqual(7500.0)
        ->and($rows[3][4])->toBeInstanceOf(NumericCell::class)
        ->and($values[3][4])->toEqual(14000.0)
        // The totals row, numbers too.
        ->and(end($values))->toEqual([null, __('ledger.trial.total'), null, 14000.0, 14000.0]);

    // The PDF renders as well; the screen offers both.
    expect(app(ExportReport::class)->now($report, ['to' => '2026-11-30'], ReportFormat::Pdf))->toStartWith('%PDF');
    Livewire::test(TrialBalanceScreen::class)->assertSee(__('ui.export.xlsx'))->call('export', 'xlsx')->assertOk();
});
