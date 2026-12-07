<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\CreateFiscalYear;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Queries\BalanceReads;
use App\Modules\Ledger\Reports\IncomeAndExpenditure;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Reporting\Actions\ExportReport;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Support\ActsInSchool;
use Tests\Support\Postings;

/*
 * Income and expenditure (design 8.1; plan G1, M14): income and expenditure under their groups for a range, the
 * comparison beside it, ending with "Surplus (deficit)". Fee concessions (4100) are income's deduction, never an
 * expense.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2028-05-10 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** A school with its 2027 and 2028 books, switched over on 1 January 2027. */
function ieBooks(): School
{
    $school = School::factory()->create();
    booksOf($school);
    app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2028-01-01'));

    return $school;
}

/**
 * The report's rows for $params.
 *
 * @param  array<string, string>  $params
 * @return list<array<string, mixed>>
 */
function ieRows(array $params): array
{
    return iterator_to_array(app(ReportRegistry::class)->get(IncomeAndExpenditure::KEY)->rows($params), false);
}

/**
 * The last row of $rows ("Surplus (deficit)").
 *
 * @param  list<array<string, mixed>>  $rows
 * @return array<string, mixed>
 */
function ieLast(array $rows): array
{
    return $rows === [] ? throw new RuntimeException('No rows.') : $rows[count($rows) - 1];
}

/**
 * The row named $name (the first), else a failure.
 *
 * @param  list<array<string, mixed>>  $rows
 * @return array<string, mixed>
 */
function ieRow(array $rows, string $name): array
{
    foreach ($rows as $row) {
        if ($row['name'] === $name) {
            return $row;
        }
    }

    throw new RuntimeException("No row named {$name}.");
}

/**
 * The amount in $column of $row as text, or null.
 *
 * @param  array<string, mixed>  $row
 */
function ieCell(array $row, string $column = 'amount'): ?string
{
    $value = $row[$column] ?? null;

    return $value instanceof Money ? $value->formatShort() : null;
}

it('surplus equals income less expenditure', function (): void {
    ieBooks();
    $pema = (string) Str::uuid7();
    Postings::post(Postings::charge($pema, 1_500_000, '2028-03-05'));
    Postings::post(Postings::request([Postings::line('1100', Side::Debit, 20_000), Postings::line('4210', Side::Credit, 20_000)], '2028-03-31'));
    Postings::post(Postings::request([Postings::line('5110', Side::Debit, 300_000), Postings::line('1100', Side::Credit, 300_000)], '2028-03-10'));
    Postings::post(Postings::request([Postings::line('5120', Side::Debit, 120_000), Postings::line('1100', Side::Credit, 120_000)], '2028-03-12'));
    Postings::post(Postings::request([Postings::line('5220', Side::Debit, 80_000), Postings::line('1100', Side::Credit, 80_000)], '2028-03-20'));
    // Outside the range: left out.
    Postings::post(Postings::request([Postings::line('5220', Side::Debit, 99_000), Postings::line('1100', Side::Credit, 99_000)], '2028-04-01'));

    $rows = ieRows(['from' => '2028-03-01', 'to' => '2028-03-31']);

    expect(array_map(fn (array $row): array => [$row['row_kind'], $row['code'], $row['name'], ieCell($row)], $rows))->toBe([
        ['heading', null, __('ledger.statement.heading.income'), null],
        ['heading', '4000', 'Fee income', null],
        ['line', '4010', 'Tuition fees', '15,000'],
        ['total', null, __('ledger.statement.group_total', ['name' => 'Fee income']), '15,000'],
        ['heading', '4200', 'Other income', null],
        ['line', '4210', 'Bank interest', '200'],
        ['total', null, __('ledger.statement.group_total', ['name' => 'Other income']), '200'],
        ['total', null, __('ledger.statement.total.income'), '15,200'],
        ['heading', null, __('ledger.statement.heading.expense'), null],
        ['heading', '5100', 'Teaching and learning', null],
        ['line', '5110', 'Books and learning materials', '3,000'],
        ['line', '5120', 'Stationery and printing', '1,200'],
        ['total', null, __('ledger.statement.group_total', ['name' => 'Teaching and learning']), '4,200'],
        ['heading', '5200', 'Premises', null],
        ['line', '5220', 'Electricity and water', '800'],
        ['total', null, __('ledger.statement.group_total', ['name' => 'Premises']), '800'],
        ['total', null, __('ledger.statement.total.expense'), '5,000'],
        ['total', null, __('ledger.statement.surplus'), '10,200'],
    ]);

    // A deficit reads below nothing.
    $april = ieRows(['from' => '2028-04-01', 'to' => '2028-04-30']);
    expect(ieCell(ieLast($april)))->toBe('-990');
});

it('fee concessions reduce income and are not an expense', function (): void {
    ieBooks();
    $pema = (string) Str::uuid7();
    Postings::post(Postings::charge($pema, 1_000_000, '2028-02-05'));
    Postings::post(Postings::request([Postings::line('4100', Side::Debit, 250_000), Postings::line('fees.receivable', Side::Credit, 250_000, $pema)], '2028-02-06'));

    $rows = ieRows(['from' => '2028-02-01', 'to' => '2028-02-29']);
    $names = array_column($rows, 'name');
    $concessions = array_search('Fee concessions and scholarships', $names, true);
    $expenditure = array_search(__('ledger.statement.heading.expense'), $names, true);
    $totalIncome = array_search(__('ledger.statement.total.income'), $names, true);

    expect(ieCell(ieRow($rows, 'Fee concessions and scholarships')))->toBe('-2,500')
        ->and(ieCell(ieRow($rows, __('ledger.statement.total.income'))))->toBe('7,500')
        ->and($expenditure)->toBeFalse()
        ->and(is_int($concessions) && is_int($totalIncome) && $concessions < $totalIncome)->toBeTrue()
        ->and(ieCell(ieRow($rows, __('ledger.statement.surplus'))))->toBe('7,500');
});

it('the comparison column is the same months a year earlier', function (): void {
    ieBooks();
    // March and April 2027, and of 2028; February 2027 and May 2027 lie outside the comparison.
    foreach (['2027-02-28' => 1_000, '2027-03-01' => 40_000, '2027-04-30' => 2_000, '2027-05-01' => 7_000, '2028-03-15' => 50_000, '2028-04-15' => 6_000] as $date => $ngultrum) {
        Postings::post(Postings::request([Postings::line('1100', Side::Debit, $ngultrum * 100), Postings::line('4220', Side::Credit, $ngultrum * 100)], $date));
    }

    $rows = ieRows(['from' => '2028-03-01', 'to' => '2028-04-30', 'compare' => 'previous_year']);
    $donations = ieRow($rows, 'Donations and grants');
    expect(ieCell($donations))->toBe('56,000')
        ->and(ieCell($donations, 'comparison'))->toBe('42,000')
        ->and(ieCell(ieLast($rows), 'comparison'))->toBe('42,000');

    // The previous period: the two months before (January and February 2028: nothing there but the line is kept).
    $previous = ieRows(['from' => '2028-03-01', 'to' => '2028-04-30', 'compare' => 'previous_period']);
    expect(ieCell(ieRow($previous, 'Donations and grants'), 'comparison'))->toBe('0');

    // An account with a figure only in the comparison is kept; with no comparison, the column is empty.
    $may = ieRows(['from' => '2028-05-01', 'to' => '2028-05-31', 'compare' => 'previous_year']);
    expect(ieCell(ieRow($may, 'Donations and grants')))->toBe('0')
        ->and(ieCell(ieRow($may, 'Donations and grants'), 'comparison'))->toBe('7,000');
    $none = ieRows(['from' => '2028-03-01', 'to' => '2028-04-30', 'compare' => 'nonsense']);
    expect(ieRow($none, 'Donations and grants')['comparison'])->toBeNull();

    // The period says what is compared with what.
    $report = app(ReportRegistry::class)->get(IncomeAndExpenditure::KEY);
    expect($report->period(['from' => '2028-03-01', 'to' => '2028-04-30', 'compare' => 'previous_year']))->toBe(__('ledger.statement.compared', [
        'period' => __('ledger.reports.range', ['from' => '1 Mar 2028', 'to' => '30 Apr 2028']),
        'earlier' => __('ledger.reports.range', ['from' => '1 Mar 2027', 'to' => '30 Apr 2027']),
    ]));
});

it('compares a leap February with the February a year earlier, and a part month with the same days before', function (): void {
    expect(IncomeAndExpenditure::comparison(CarbonImmutable::parse('2028-02-01'), CarbonImmutable::parse('2028-02-29'), 'previous_year'))
        ->toEqual(['from' => CarbonImmutable::parse('2027-02-01'), 'to' => CarbonImmutable::parse('2027-02-28')])
        ->and(IncomeAndExpenditure::comparison(CarbonImmutable::parse('2027-02-01'), CarbonImmutable::parse('2027-02-28'), 'previous_year'))
        ->toEqual(['from' => CarbonImmutable::parse('2026-02-01'), 'to' => CarbonImmutable::parse('2026-02-28')])
        ->and(IncomeAndExpenditure::comparison(CarbonImmutable::parse('2029-02-01'), CarbonImmutable::parse('2029-02-28'), 'previous_year'))
        ->toEqual(['from' => CarbonImmutable::parse('2028-02-01'), 'to' => CarbonImmutable::parse('2028-02-29')])
        ->and(IncomeAndExpenditure::comparison(CarbonImmutable::parse('2028-03-01'), CarbonImmutable::parse('2028-05-31'), 'previous_period'))
        ->toEqual(['from' => CarbonImmutable::parse('2027-12-01'), 'to' => CarbonImmutable::parse('2028-02-29')])
        ->and(IncomeAndExpenditure::comparison(CarbonImmutable::parse('2028-03-10'), CarbonImmutable::parse('2028-03-19'), 'previous_period'))
        ->toEqual(['from' => CarbonImmutable::parse('2028-02-29'), 'to' => CarbonImmutable::parse('2028-03-09')])
        ->and(IncomeAndExpenditure::comparison(CarbonImmutable::parse('2028-03-01'), CarbonImmutable::parse('2028-03-31'), 'none'))->toBeNull();
});

it('income and expenditure for the year equals the income and expense lines of the trial balance', function (): void {
    ieBooks();
    $pema = (string) Str::uuid7();
    Postings::post(Postings::charge($pema, 2_000_000, '2028-01-05'));
    Postings::post(Postings::request([Postings::line('4100', Side::Debit, 100_000), Postings::line('fees.receivable', Side::Credit, 100_000, $pema)], '2028-01-06'));
    Postings::post(Postings::request([Postings::line('5310', Side::Debit, 450_000), Postings::line('1100', Side::Credit, 450_000)], '2028-02-10'));
    // Income refunded on an expense account's other side: an expense reads below nothing, never left out.
    Postings::post(Postings::request([Postings::line('1100', Side::Debit, 10_000), Postings::line('5430', Side::Credit, 10_000)], '2028-03-10'));
    // The year before: not this year's.
    Postings::post(Postings::request([Postings::line('5310', Side::Debit, 70_000), Postings::line('1100', Side::Credit, 70_000)], '2027-12-31'));

    $rows = ieRows(['from' => '2028-01-01', 'to' => '2028-12-31']);
    $income = Money::zero();
    $expense = Money::zero();
    foreach (BalanceReads::trialBalance(CarbonImmutable::parse('2028-01-01'), CarbonImmutable::parse('2028-12-31')) as $line) {
        match ($line['type']) {
            AccountType::Income => $income = $income->plus($line['credit'])->minusAllowingNegative($line['debit']),
            AccountType::Expense => $expense = $expense->plus($line['debit'])->minusAllowingNegative($line['credit']),
            default => null,
        };
    }

    expect(ieRow($rows, __('ledger.statement.total.income'))['amount'])->toEqual($income)
        ->and(ieRow($rows, __('ledger.statement.total.expense'))['amount'])->toEqual($expense)
        ->and(ieLast($rows)['amount'])->toEqual($income->minusAllowingNegative($expense))
        ->and($income->formatShort())->toBe('19,000')
        ->and($expense->formatShort())->toBe('4,400')
        ->and(ieCell(ieRow($rows, 'Travel and transport')))->toBe('-100');
});

it('exports income and expenditure to Excel with a deduction as a negative number and headings without amounts', function (): void {
    $school = ieBooks();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Accountant));
    $pema = (string) Str::uuid7();
    Postings::post(Postings::charge($pema, 1_000_000, '2028-02-05'));
    Postings::post(Postings::request([Postings::line('4100', Side::Debit, 250_000), Postings::line('fees.receivable', Side::Credit, 250_000, $pema)], '2028-02-06'));

    $report = app(ReportRegistry::class)->get(IncomeAndExpenditure::KEY);
    $bytes = app(ExportReport::class)->now($report, ['from' => '2028-02-01', 'to' => '2028-02-29', 'compare' => 'none'], ReportFormat::Xlsx);
    $path = (string) tempnam(sys_get_temp_dir(), 'income-and-expenditure-');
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
    $byName = [];
    foreach ($values as $i => $row) {
        $name = $row[1] ?? null;
        if (is_string($name)) {
            $byName[$name] = $i;
        }
    }

    $concession = $byName['Fee concessions and scholarships'];
    $heading = $byName[__('ledger.statement.heading.income')];
    expect($values[0])->toBe([__('ledger.books.code'), __('ledger.books.account'), __('ledger.statement.this_period'), __('ledger.statement.comparison'), __('ledger.statement.budget'), __('ledger.statement.variance')])
        ->and($rows[$concession][2])->toBeInstanceOf(NumericCell::class)
        ->and($values[$concession][2])->toEqual(-2500.0)
        ->and($rows[$heading][2] ?? null)->not->toBeInstanceOf(NumericCell::class)
        ->and($values[$heading][2] ?? '')->toBe('')
        ->and($values[$byName[__('ledger.statement.surplus')]][2])->toEqual(7500.0);
});
