<?php

declare(strict_types=1);

namespace App\Modules\Fees\Reports;

use App\Modules\Fees\Queries\VoidedReceipts as VoidedList;
use App\Platform\Ui\Table\Column;

/**
 * Voided receipts over a range (`from`, `to`; design 8.1; C14, carry 6): each receipt voided, by the day the books
 * date its void (the reversal journal's day), with the day it was recorded for, its amount and method, who voided it
 * and the reason.
 */
final class VoidedReceipts extends FeeReport
{
    public const string KEY = FeeReports::VOIDED_RECEIPTS;

    public function period(array $params): string
    {
        return FeeReports::rangeText(...FeeReports::range($params));
    }

    public function columns(): array
    {
        return [
            Column::make('name', 'fees.reports.column.receipt'),
            Column::make('entry_date', 'fees.reports.column.entry_date'),
            Column::make('voided_on', 'fees.reports.column.voided_on'),
            Column::make('amount', 'fees.reports.column.amount'),
            Column::make('method', 'fees.reports.column.method'),
            Column::make('voided_by', 'fees.reports.column.voided_by'),
            Column::make('reason', 'fees.reports.column.reason'),
        ];
    }

    public function rows(array $params): iterable
    {
        foreach (VoidedList::between(...FeeReports::range($params)) as ['payment' => $payment, 'voidedOn' => $day]) {
            yield [
                'name' => $payment->receipt_no,
                'entry_date' => FeeReports::dayText($payment->entry_date),
                'voided_on' => FeeReports::dayText($day),
                'amount' => $payment->amount,
                'method' => (string) __('fees.payment.method.'.$payment->method->value),
                'voided_by' => $payment->voidedBy?->display_name,
                'reason' => $payment->void_reason,
            ];
        }
    }
}
