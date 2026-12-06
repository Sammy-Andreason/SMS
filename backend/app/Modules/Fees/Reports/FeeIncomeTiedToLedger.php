<?php

declare(strict_types=1);

namespace App\Modules\Fees\Reports;

use App\Modules\Fees\Calculation\IncomeTie;
use App\Modules\Fees\Queries\FeeIncome;
use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Platform\Money\Money;
use App\Platform\Ui\Table\Column;

/**
 * Fee income by head and by class, tied to the ledger (design 8.1, ARCHITECTURE 4.5; C14) over a range (`from`, `to`):
 * a row per head (charged, cancelled, income = charged less cancelled, concessions, net), their total, a row per
 * class (the subledger's view of the same income) and theirs; then a row per account the heads post to: what Fees
 * says it moved (its heads' income on an income account, less their concessions on a concession account, signed as
 * the books sign an income account) beside its net movement in the books (AccountTotals) and the difference; then the
 * differences of them all added by size (so one cannot hide another), which must be nothing.
 *
 * The tie is per account, not per head: heads share accounts (every head's concessions go to one by default), and a
 * charge keeps no account of its own, so each head's rows count on the account the head names now. An account changed
 * on a head after it was charged, or a manual journal on a fee income account, shows as a difference: printed, never
 * hidden.
 */
final class FeeIncomeTiedToLedger extends FeeReport
{
    public const string KEY = FeeReports::INCOME;

    public function period(array $params): string
    {
        return FeeReports::rangeText(...FeeReports::range($params));
    }

    public function columns(): array
    {
        return [
            Column::make('name', 'fees.reports.column.name'),
            Column::make('charged', 'fees.reports.column.charged'),
            Column::make('cancelled', 'fees.reports.column.cancelled'),
            Column::make('income', 'fees.reports.column.income'),
            Column::make('concessions', 'fees.reports.column.concessions'),
            Column::make('net', 'fees.reports.column.net_income'),
            Column::make('books', 'fees.reports.column.books'),
            Column::make('difference', 'fees.reports.column.difference'),
        ];
    }

    public function rows(array $params): iterable
    {
        [$from, $to] = FeeReports::range($params);
        $heads = FeeIncome::by('head', $from, $to);
        foreach (['head' => $heads, 'class' => FeeIncome::by('class', $from, $to)] as $by => $rows) {
            $total = ['charged' => Money::zero(), 'cancelled' => Money::zero(), 'conceded' => Money::zero()];
            foreach ($rows as $row) {
                yield self::figures($row['name'], $row);
                foreach ($total as $figure => $amount) {
                    $total[$figure] = $amount->plus($row[$figure]);
                }
            }
            yield self::figures((string) __('fees.reports.income.total_by_'.$by), $total);
        }

        $expected = IncomeTie::expected($heads, FeeIncome::accounts());
        $totals = app(AccountTotals::class);
        $books = [];
        foreach (array_keys($expected) as $accountId) {
            $books[$accountId] = $totals->net((string) $accountId, $from, $to);
        }
        $tie = IncomeTie::differences($expected, $books);
        $names = app(ChartAccounts::class)->labels(array_map(strval(...), array_keys($expected)));
        foreach ($tie['lines'] as $accountId => $line) {
            yield ['name' => $names[$accountId] ?? (string) $accountId, 'income' => $line['fees'], 'books' => $line['books'], 'difference' => $line['difference']];
        }
        yield ['name' => (string) __('fees.reports.income.differences'), 'difference' => $tie['total']];
    }

    /**
     * @param  array{charged: Money, cancelled: Money, conceded: Money}  $figures
     * @return array<string, scalar|Money|null>
     */
    private static function figures(string $name, array $figures): array
    {
        $income = $figures['charged']->minusAllowingNegative($figures['cancelled']);

        return ['name' => $name, 'charged' => $figures['charged'], 'cancelled' => $figures['cancelled'], 'income' => $income, 'concessions' => $figures['conceded'], 'net' => $income->minusAllowingNegative($figures['conceded'])];
    }
}
