<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Reports;

use App\Modules\Ledger\Calculation\AccumulatedSurplus;
use App\Modules\Ledger\Calculation\StatementRows;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Queries\StatementReads;
use App\Modules\Ledger\Support\LedgerText;
use App\Platform\Money\Money;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;

/**
 * Income and expenditure (design 8.1; plan G1, M14; D37, D47): income and expenditure from `from` to `to` under their
 * groups, with a total per group and per type (StatementRows), and beside them the comparison `compare` asks for (none,
 * the period just before, or the same days a year earlier); it ends with "Surplus (deficit)". Fee concessions (4100)
 * are income's deduction. Every journal in the range counts, whatever its kind. Each row carries its `row_kind`, which
 * the kit's table and the PDF style.
 *
 * The columns are fixed (Report::columns() takes no params): with no comparison its column is empty. G3 adds the
 * budget and the variance as further columns.
 *
 * @phpstan-import-type StatementRow from StatementRows
 */
final class IncomeAndExpenditure extends LedgerReport
{
    public const string KEY = 'ledger.income_and_expenditure';

    /** What `compare` may ask for; the first is the default. */
    public const array COMPARE = ['none', 'previous_period', 'previous_year'];

    private const array TYPES = [AccountType::Income, AccountType::Expense];

    public function period(array $params): string
    {
        $to = self::to($params);
        $from = self::from($params, $to);
        $period = self::range($from, $to);
        $earlier = self::comparison($from, $to, self::compare($params));

        return $earlier === null ? $period : (string) __('ledger.statement.compared', ['period' => $period, 'earlier' => self::range($earlier['from'], $earlier['to'])]);
    }

    public function columns(): array
    {
        return [
            Column::make('code', 'ledger.books.code'),
            Column::make('name', 'ledger.books.account'),
            Column::make('amount', 'ledger.statement.this_period'),
            Column::make('comparison', 'ledger.statement.comparison'),
        ];
    }

    public function rows(array $params): iterable
    {
        $to = self::to($params);
        $from = self::from($params, $to);
        $earlier = self::comparison($from, $to, self::compare($params));

        // One map of account id to figure per column: this period, then the comparison when asked for.
        $columns = [StatementReads::movement($from, $to, self::TYPES)];
        if ($earlier !== null) {
            $columns[] = StatementReads::movement($earlier['from'], $earlier['to'], self::TYPES);
        }

        $accounts = StatementReads::accounts(self::TYPES);
        $types = array_column($accounts, 'type', 'id');
        $rows = array_map(self::row(...), StatementRows::grouped($accounts, ...$columns));

        // Surplus (deficit): income less expenditure, per column.
        $surplus = array_map(fn (array $column): Money => AccumulatedSurplus::forYear(self::total($column, $types, AccountType::Income), self::total($column, $types, AccountType::Expense)), $columns);
        $rows[] = self::row(['row_kind' => 'total', 'code' => null, 'label' => (string) __('ledger.statement.surplus'), 'amounts' => $surplus]);

        return $rows;
    }

    /**
     * `compare` from $params: one of COMPARE, else none.
     *
     * @param  array<string, mixed>  $params
     */
    public static function compare(array $params): string
    {
        $compare = $params['compare'] ?? null;

        return is_string($compare) && in_array($compare, self::COMPARE, true) ? $compare : self::COMPARE[0];
    }

    /**
     * The range $from to $to is compared with: `previous_year` the same days a year earlier (a month's end stays its
     * month's end, so February 2028 to its 29th is compared with February 2027 to its 28th); `previous_period` the
     * same number of whole months just before when the range is whole months, else the same number of days just
     * before; `none` nothing.
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable}|null
     */
    public static function comparison(CarbonImmutable $from, CarbonImmutable $to, string $compare): ?array
    {
        $wholeMonths = $from->day === 1 && $to->day === $to->daysInMonth;

        return match ($compare) {
            'previous_year' => [
                'from' => $from->subYearNoOverflow(),
                'to' => $to->day === $to->daysInMonth ? $to->subYearNoOverflow()->lastOfMonth() : $to->subYearNoOverflow(),
            ],
            'previous_period' => [
                'from' => $wholeMonths
                    ? $from->subMonthsNoOverflow(($to->year - $from->year) * 12 + $to->month - $from->month + 1)
                    : $from->subDays((int) $from->diffInDays($to) + 1),
                'to' => $from->subDay(),
            ],
            default => null,
        };
    }

    /**
     * A statement row as the report's row: its label in `name`, its figures in the columns.
     *
     * @param  StatementRow  $row
     * @return array{row_kind: string, code: string|null, name: string, amount: Money|null, comparison: Money|null}
     */
    private static function row(array $row): array
    {
        return ['row_kind' => $row['row_kind'], 'code' => $row['code'], 'name' => $row['label'], 'amount' => $row['amounts'][0] ?? null, 'comparison' => $row['amounts'][1] ?? null];
    }

    /**
     * The total of $column's accounts of $type.
     *
     * @param  array<string, Money>  $column
     * @param  array<string, AccountType>  $types
     */
    private static function total(array $column, array $types, AccountType $type): Money
    {
        return Money::sum(array_filter($column, fn (Money $figure, string $id): bool => ($types[$id] ?? null) === $type, ARRAY_FILTER_USE_BOTH));
    }

    private static function range(CarbonImmutable $from, CarbonImmutable $to): string
    {
        return (string) __('ledger.reports.range', ['from' => LedgerText::day($from), 'to' => LedgerText::day($to)]);
    }
}
