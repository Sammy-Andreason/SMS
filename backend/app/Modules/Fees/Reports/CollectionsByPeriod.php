<?php

declare(strict_types=1);

namespace App\Modules\Fees\Reports;

use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Queries\FeeCollections;
use App\Modules\Ledger\Contracts\AccountTotals;
use App\Platform\Money\Money;
use App\Platform\Ui\Table\Column;

/**
 * Collections over a range (`from`, `to`; design 8.1, C14), by day, month, head, class or method (`by`, default day):
 * what was recorded (by the journal's day), what was voided (by the reversal's day in the books, carry 2) and the net,
 * a row per group, then the total; then the debits the fee payments' journals put on the deposit accounts the range's
 * payments went into (AccountTotals, source `fees.payment`, review I2) beside the total recorded, and the difference,
 * which must be nothing; then those accounts' other debits in the range (refund voids, opening balances, banking,
 * manual journals), printed apart as information. By head or class, a payment is split as it was
 * recorded (FeeCollections), the rest of it in advance.
 */
final class CollectionsByPeriod extends FeeReport
{
    public const string KEY = FeeReports::COLLECTIONS;

    public function period(array $params): string
    {
        [$from, $to] = FeeReports::range($params);

        return FeeReports::rangeText($from, $to).' · '.__('fees.reports.by.'.self::by($params));
    }

    public function columns(): array
    {
        return [
            Column::make('name', 'fees.reports.column.name'),
            Column::make('receipts', 'fees.reports.column.receipts'),
            Column::make('recorded', 'fees.reports.column.recorded'),
            Column::make('voided', 'fees.reports.column.voided'),
            Column::make('net', 'fees.reports.column.net'),
        ];
    }

    public function rows(array $params): iterable
    {
        [$from, $to] = FeeReports::range($params);
        $recorded = Money::zero();
        $voided = Money::zero();
        foreach (FeeCollections::grouped($from, $to, self::by($params)) as $group) {
            yield ['name' => $group['label'], 'receipts' => $group['receipts'], 'recorded' => $group['recorded'], 'voided' => $group['voided'], 'net' => $group['recorded']->minusAllowingNegative($group['voided'])];
            $recorded = $recorded->plus($group['recorded']);
            $voided = $voided->plus($group['voided']);
        }
        yield ['name' => (string) __('fees.reports.total'), 'recorded' => $recorded, 'voided' => $voided, 'net' => $recorded->minusAllowingNegative($voided)];

        $books = app(AccountTotals::class);
        $payments = Money::zero();
        $all = Money::zero();
        foreach (FeeCollections::depositAccountIds($from, $to) as $accountId) {
            $payments = $payments->plus($books->debits($accountId, $from, $to, [PaymentRecorded::SOURCE_TYPE]));
            $all = $all->plus($books->debits($accountId, $from, $to));
        }
        yield ['name' => (string) __('fees.reports.books_debits'), 'recorded' => $payments];
        yield ['name' => (string) __('fees.reports.difference'), 'recorded' => $recorded->minusAllowingNegative($payments)];
        yield ['name' => (string) __('fees.reports.other_debits'), 'recorded' => $all->minusAllowingNegative($payments)];
    }

    /** @param  array<string, mixed>  $params */
    public static function by(array $params): string
    {
        $by = $params['by'] ?? null;

        return is_string($by) && in_array($by, FeeCollections::BY, true) ? $by : 'day';
    }
}
