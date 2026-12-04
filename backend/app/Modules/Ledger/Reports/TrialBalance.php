<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Reports;

use App\Modules\Ledger\Queries\BalanceReads;
use App\Modules\Ledger\Support\LedgerText;
use App\Platform\Money\Money;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;

/**
 * The trial balance (design 7.2, 8.1; Review Focus 7): every account's balance as of `to`, or with `from` its movement
 * from `from` to `to`, on the side it stands (BalanceReads::trialBalance), then the totals of the two columns, which
 * always agree. Each row carries its `account_id`, which the screen links to the general ledger.
 */
final class TrialBalance extends LedgerReport
{
    public const string KEY = 'ledger.trial_balance';

    public function period(array $params): string
    {
        ['from' => $from, 'to' => $to] = self::range($params);

        return $from === null
            ? (string) __('ledger.trial.as_of', ['date' => LedgerText::day($to)])
            : (string) __('ledger.reports.range', ['from' => LedgerText::day($from), 'to' => LedgerText::day($to)]);
    }

    public function columns(): array
    {
        return [
            Column::make('code', 'ledger.books.code'),
            Column::make('name', 'ledger.books.account'),
            Column::make('type', 'ledger.books.type'),
            Column::make('debit', 'ledger.trial.debit'),
            Column::make('credit', 'ledger.trial.credit'),
        ];
    }

    public function rows(array $params): iterable
    {
        $lines = self::lines($params);
        $totals = self::totals($lines);

        return [...$lines, ['code' => null, 'name' => (string) __('ledger.trial.total'), 'type' => null, 'debit' => $totals['debit'], 'credit' => $totals['credit']]];
    }

    /**
     * Each account's row (BalanceReads::trialBalance) with its type in words and its `account_id` for the drill.
     *
     * @param  array<string, mixed>  $params
     * @return list<array{account_id: string, code: string, name: string, type: string, debit: Money, credit: Money}>
     */
    public static function lines(array $params): array
    {
        ['from' => $from, 'to' => $to] = self::range($params);

        $lines = [];
        foreach (BalanceReads::trialBalance($from, $to) as $row) {
            $lines[] = [...$row, 'type' => (string) __('ledger.account_type.'.$row['type']->value)];
        }

        return $lines;
    }

    /**
     * The two columns' totals of $lines.
     *
     * @param  list<array{debit: Money, credit: Money, ...}>  $lines
     * @return array{debit: Money, credit: Money}
     */
    public static function totals(array $lines): array
    {
        return [
            'debit' => Money::sum(array_column($lines, 'debit')),
            'credit' => Money::sum(array_column($lines, 'credit')),
        ];
    }

    /**
     * The range $params ask for: `to` (today by default) and, for a movement, `from` (the first of `to`'s month when
     * it cannot be read or is after `to`); `from` empty or missing asks for the balances as of `to`.
     *
     * @param  array<string, mixed>  $params
     * @return array{from: CarbonImmutable|null, to: CarbonImmutable}
     */
    public static function range(array $params): array
    {
        $to = self::to($params);

        return ['from' => ($params['from'] ?? '') === '' ? null : self::from($params, $to), 'to' => $to];
    }
}
