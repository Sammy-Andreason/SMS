<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Reports;

use App\Modules\Ledger\Calculation\CashFlow;
use App\Modules\Ledger\Queries\CashFlowReads;
use App\Modules\Ledger\Support\LedgerText;
use App\Platform\Money\Money;
use App\Platform\Ui\Table\Column;

/**
 * The cash flow statement by the direct method (design 8.3 with the B1 amendment; plan G2; D50) from `from` to `to`:
 * operating, investing and financing activities (CashFlow over CashFlowReads::nonMoneyLines), each with its total, then
 * "Net change in cash and bank", "Cash and bank at the start", "Cash and bank at the end" and "Difference from the money
 * accounts (must be nothing)".
 *
 * The journals that set the books up (opening journals, the outstanding items at switch-over, their reversals) are not
 * cash movements of the period: they are left out of the sections and their money lines are counted "at the start",
 * which is the money accounts' balance before `from` plus those lines dated in the range; so the start plus the net
 * change is the end in the switch-over month too. The end is its own read of the money accounts' balance on `to`, so
 * the difference is a real check of the sections against the books, not a sum that cannot fail.
 *
 * @phpstan-import-type CashFlowRow from CashFlow
 */
final class CashFlowStatement extends LedgerReport
{
    public const string KEY = 'ledger.cash_flow';

    public function period(array $params): string
    {
        $to = self::to($params);

        return (string) __('ledger.reports.range', ['from' => LedgerText::day(self::from($params, $to)), 'to' => LedgerText::day($to)]);
    }

    public function columns(): array
    {
        return [
            Column::make('name', 'ledger.cash_flow.item'),
            Column::make('amount', 'ledger.statement.amount'),
        ];
    }

    public function rows(array $params): iterable
    {
        $to = self::to($params);
        $from = self::from($params, $to);
        $flow = CashFlow::statement(CashFlowReads::nonMoneyLines($from, $to));

        $rows = [
            ...self::section((string) __('ledger.cash_flow.heading.operating'), $flow['operating'], (string) __('ledger.cash_flow.operating_total')),
            ...self::section((string) __('ledger.cash_flow.heading.investing'), $flow['investing'], (string) __('ledger.cash_flow.investing_total')),
            ...self::section((string) __('ledger.cash_flow.heading.financing'), $flow['financing'], (string) __('ledger.cash_flow.financing_total')),
        ];

        $start = CashFlowReads::balance($from->subDay())->plus(CashFlowReads::setUpMoney($from, $to));
        $end = CashFlowReads::balance($to);
        $rows[] = self::row('total', (string) __('ledger.cash_flow.net_change'), $flow['net']);
        $rows[] = self::row('line', (string) __('ledger.cash_flow.start'), $start);
        $rows[] = self::row('total', (string) __('ledger.cash_flow.end'), $end);
        $rows[] = self::row('total', (string) __('ledger.cash_flow.difference'), $end->minusAllowingNegative($start)->minusAllowingNegative($flow['net']));

        return $rows;
    }

    /**
     * A section: its heading, its rows and its total (shown even with no rows).
     *
     * @param  list<CashFlowRow>  $lines
     * @return list<array{row_kind: string, name: string, amount: Money|null}>
     */
    private static function section(string $heading, array $lines, string $total): array
    {
        $rows = [self::row('heading', $heading, null)];
        $sum = Money::zero();
        foreach ($lines as $line) {
            $rows[] = self::row('line', $line['label'], $line['amount']);
            $sum = $sum->plus($line['amount']);
        }
        $rows[] = self::row('total', $total, $sum);

        return $rows;
    }

    /** @return array{row_kind: string, name: string, amount: Money|null} */
    private static function row(string $kind, string $name, ?Money $amount): array
    {
        return ['row_kind' => $kind, 'name' => $name, 'amount' => $amount];
    }
}
