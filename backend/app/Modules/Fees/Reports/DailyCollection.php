<?php

declare(strict_types=1);

namespace App\Modules\Fees\Reports;

use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Queries\FeeCollections;
use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Platform\Money\Money;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;

/**
 * The cashier's day sheet (design 8.1; C14): what was recorded on a day (`day`, default today), by method and by
 * deposit account, then every receipt. A receipt counts on its journal's day (its entry date), voided or not, with
 * what has been voided of it by the time the sheet is printed beside it (so a sheet printed again after a void shows
 * it). Each deposit account's row ties the day's receipts to the debits the fee payments' journals put on that account
 * that day (AccountTotals, source `fees.payment`, review I2): the difference must be nothing. The account's other
 * debits that day (a paid refund's void, an opening balance, a manual journal) are printed beside it, apart.
 */
final class DailyCollection extends FeeReport
{
    public const string KEY = FeeReports::DAILY_COLLECTION;

    public function period(array $params): string
    {
        return FeeReports::dayText($this->day($params));
    }

    public function columns(): array
    {
        return [
            Column::make('name', 'fees.reports.column.name'),
            Column::make('student', 'fees.reports.column.student'),
            Column::make('method', 'fees.reports.column.method'),
            Column::make('account', 'fees.reports.column.account'),
            Column::make('amount', 'fees.reports.column.amount'),
            Column::make('voided', 'fees.reports.column.voided_as_printed'),
            Column::make('books', 'fees.reports.column.payment_debits'),
            Column::make('difference', 'fees.reports.column.difference'),
            Column::make('other', 'fees.reports.column.other_debits'),
        ];
    }

    public function rows(array $params): iterable
    {
        $day = $this->day($params);
        $by = FeeCollections::recordedBy($day, $day);
        $books = app(AccountTotals::class);
        $accountIds = array_map(strval(...), array_keys($by['account']));
        $accounts = app(ChartAccounts::class)->labels($accountIds);
        $paymentDebits = $books->debitsByAccount($accountIds, $day, $day, [PaymentRecorded::SOURCE_TYPE]);
        $allDebits = $books->debitsByAccount($accountIds, $day, $day);

        $total = Money::zero();
        $voided = Money::zero();
        foreach ($by['method'] as $method => $figures) {
            yield ['name' => (string) __('fees.payment.method.'.$method), 'amount' => $figures['amount'], 'voided' => $figures['voided']];
            $total = $total->plus($figures['amount']);
            $voided = $voided->plus($figures['voided']);
        }
        yield ['name' => (string) __('fees.reports.total'), 'amount' => $total, 'voided' => $voided];

        foreach ($by['account'] as $accountId => $figures) {
            $accountId = (string) $accountId;
            $payments = $paymentDebits[$accountId] ?? Money::zero();
            yield [
                'name' => $accounts[$accountId] ?? '',
                'amount' => $figures['amount'],
                'books' => $payments,
                'difference' => $figures['amount']->minusAllowingNegative($payments),
                'other' => ($allDebits[$accountId] ?? Money::zero())->minusAllowingNegative($payments),
            ];
        }

        foreach (FeeCollections::receiptsOn($day) as $receipt) {
            $amount = Money::chhetrum((int) $receipt->amount);
            yield [
                'name' => $receipt->receipt_no,
                'student' => $receipt->students,
                'method' => (string) __('fees.payment.method.'.$receipt->method),
                'account' => $accounts[(string) $receipt->deposit_account_id] ?? '',
                'amount' => $amount,
                'voided' => $receipt->voided ? $amount : null,
            ];
        }
    }

    /** @param  array<string, mixed>  $params */
    private function day(array $params): CarbonImmutable
    {
        return FeeReports::day($params, 'day', app(SchoolClock::class)->today());
    }
}
