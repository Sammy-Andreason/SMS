<?php

declare(strict_types=1);

namespace App\Modules\Payables\Reports;

use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Payables\PettyCashRowKind;
use App\Modules\Payables\Queries\PettyCashReads;
use App\Modules\Payables\Support\PaymentAccounts;
use App\Platform\Money\Money;
use App\Platform\Ui\Table\Column;

/**
 * The petty cash book (design 8.1; plan E5): one float (`account`, one of the school's live floats, else the first) over
 * a range (`from`, `to`; this month to today by default): the balance brought forward, then each voucher with the
 * balance after it, a voided one marked (`voided`; struck through on screen) and its money back on its own row on its
 * reversal's day, and what else moved the float that day (a top-up, a journal) as one row (PettyCashReads::book(), one
 * ledger read); then the balance at the end, the float's balance in the ledger on the last day and the difference,
 * which must be nothing. A voucher's row carries its id (`voucher_id`, no column) for the screen's link to its page.
 */
final class PettyCashBook extends PayablesReport
{
    public const string KEY = self::PETTY_CASH_BOOK;

    public function period(array $params): string
    {
        $floats = app(PaymentAccounts::class)->pettyCash();
        $account = self::float($params, $floats);
        $range = self::rangeText(...self::range($params));

        return $account === null ? $range : ($floats[$account] ?? '').' · '.$range;
    }

    public function columns(): array
    {
        return [
            Column::make('date', 'payables.reports.column.date'),
            Column::make('voucher_no', 'payables.reports.column.voucher_no'),
            Column::make('payee', 'payables.reports.column.payee'),
            Column::make('description', 'payables.reports.column.description'),
            Column::make('out', 'payables.reports.column.out'),
            Column::make('in', 'payables.reports.column.in'),
            Column::make('balance', 'payables.reports.column.balance'),
            Column::make('voided', 'payables.reports.column.voided_voucher'),
        ];
    }

    public function rows(array $params): iterable
    {
        $account = self::float($params);
        if ($account === null) {
            return;
        }
        [$from, $to] = self::range($params);
        $book = app(PettyCashReads::class)->book($account, $from, $to);

        yield ['date' => self::dayText($from), 'payee' => (string) __('payables.reports.petty_cash.opening'), 'balance' => $book['opening']];
        foreach ($book['rows'] as $row) {
            $voucher = $row->voucher;
            $out = $row->change->compare(Money::zero()) < 0;
            yield [
                'date' => self::dayText($row->date),
                'voucher_no' => $voucher?->voucher_no,
                'payee' => match ($row->kind) {
                    PettyCashRowKind::Other => (string) __('payables.petty_cash.other_entries'),
                    PettyCashRowKind::Void => (string) __('payables.petty_cash.void_back', ['payee' => $voucher->payee ?? '']),
                    PettyCashRowKind::Voucher => $voucher->payee ?? '',
                },
                'description' => $voucher->description ?? '',
                'out' => $out ? $row->change->abs() : null,
                'in' => $out ? null : $row->change,
                'balance' => $row->balance,
                'voided' => $row->kind === PettyCashRowKind::Voucher && $voucher?->voided_at !== null,
                'voucher_id' => $voucher?->id,
            ];
        }

        $books = app(AccountTotals::class)->balance($account, $to);
        yield ['date' => self::dayText($to), 'payee' => (string) __('payables.reports.petty_cash.closing'), 'balance' => $book['closing']];
        yield ['payee' => (string) __('payables.reports.books_float'), 'balance' => $books];
        yield ['payee' => (string) __('payables.reports.difference'), 'balance' => $book['closing']->minusAllowingNegative($books)];
    }
}
