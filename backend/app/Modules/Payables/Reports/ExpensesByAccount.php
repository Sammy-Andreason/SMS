<?php

declare(strict_types=1);

namespace App\Modules\Payables\Reports;

use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Payables\Posting\BillApproved;
use App\Modules\Payables\Queries\PayablesReportReads;
use App\Platform\Money\Money;
use App\Platform\Ui\Table\Column;

/**
 * Expenses by account (design 8.1; plan E5): over a range (`from`, `to`; this month to today by default), a row per
 * account the bills were charged to (an expense, or equipment, ruling 6), in code order: what bills charged it (by
 * entry date, a bill since voided too, since its journal stands on that day), what voids gave back (by the reversal's
 * day) and the net; beside what was charged, the debits the bills' journals put on the account in the range
 * (AccountTotals::debitsByAccount, source `payables.bill`, one read for every account) and the difference, which must be
 * nothing. Then the total, with the ledger's figure and the difference too. An opening bill
 * is no expense (it debits opening balance equity), so it is left out, and so is 3900.
 */
final class ExpensesByAccount extends PayablesReport
{
    public const string KEY = self::EXPENSES_BY_ACCOUNT;

    public function period(array $params): string
    {
        return self::rangeText(...self::range($params));
    }

    public function columns(): array
    {
        return [
            Column::make('name', 'payables.reports.column.account'),
            Column::make('charged', 'payables.reports.column.charged'),
            Column::make('voided', 'payables.reports.column.voided'),
            Column::make('net', 'payables.reports.column.net'),
            Column::make('books', 'payables.reports.column.books_debits'),
            Column::make('difference', 'payables.reports.column.difference'),
        ];
    }

    public function rows(array $params): iterable
    {
        [$from, $to] = self::range($params);
        $groups = app(PayablesReportReads::class)->expenses($from, $to, 'account');
        $labels = app(ChartAccounts::class)->labels(array_keys($groups));
        // In code order: the label starts with the code.
        uksort($groups, fn (string $a, string $b): int => strcmp($labels[$a] ?? $a, $labels[$b] ?? $b));

        // The bills' debits on every account printed, in one ledger read.
        $books = app(AccountTotals::class)->debitsByAccount(array_keys($groups), $from, $to, [BillApproved::SOURCE_TYPE]);
        $charged = Money::zero();
        $voided = Money::zero();
        $debits = Money::zero();
        foreach ($groups as $accountId => $group) {
            $accountId = (string) $accountId;
            $debit = $books[$accountId] ?? Money::zero();
            yield [
                'name' => $labels[$accountId] ?? $accountId,
                'charged' => $group['charged'],
                'voided' => $group['voided'],
                'net' => $group['charged']->minusAllowingNegative($group['voided']),
                'books' => $debit,
                'difference' => $group['charged']->minusAllowingNegative($debit),
            ];
            $charged = $charged->plus($group['charged']);
            $voided = $voided->plus($group['voided']);
            $debits = $debits->plus($debit);
        }
        yield [
            'name' => (string) __('payables.reports.total'),
            'charged' => $charged,
            'voided' => $voided,
            'net' => $charged->minusAllowingNegative($voided),
            'books' => $debits,
            'difference' => $charged->minusAllowingNegative($debits),
        ];
    }
}
