<?php

declare(strict_types=1);

namespace App\Modules\Payables\Reports;

use App\Modules\Payables\Queries\PayablesReportReads;
use App\Platform\Money\Money;
use App\Platform\Ui\Table\Column;

/**
 * Due this week (design 8.1; plan E5): the approved bills that still owe something (BillReads) and fall due by the
 * seventh day from today, today included, overdue ones too (ruling: what must be paid by the end of the week), oldest
 * due first: the due day, whether it is overdue, the supplier's number, the supplier, what it was for and what it owes;
 * then the total. Each row carries its bill's id (`bill_id`, no column) for the screen's link to the bill's page.
 */
final class DueThisWeek extends PayablesReport
{
    public const string KEY = self::DUE_THIS_WEEK;

    /** The days ahead, today being the first, that make "this week". */
    public const int DAYS = 7;

    public function period(array $params): string
    {
        $today = self::today();

        return (string) __('payables.reports.due_by', ['day' => self::dayText($today->addDays(self::DAYS - 1))]);
    }

    public function columns(): array
    {
        return [
            Column::make('due_on', 'payables.reports.column.due_on'),
            Column::make('overdue', 'payables.reports.column.overdue'),
            Column::make('number', 'payables.reports.column.number'),
            Column::make('supplier', 'payables.reports.column.supplier'),
            Column::make('description', 'payables.reports.column.description'),
            Column::make('owed', 'payables.reports.column.owed'),
        ];
    }

    public function rows(array $params): iterable
    {
        $today = self::today();
        $total = Money::zero();
        foreach (app(PayablesReportReads::class)->owing($today->addDays(self::DAYS - 1)) as ['bill' => $bill, 'owed' => $owed]) {
            yield [
                'due_on' => self::dayText($bill->due_on),
                'overdue' => $bill->due_on->lessThan($today),
                'number' => $bill->supplier_bill_no ?? (string) __('payables.reports.no_number'),
                'supplier' => $bill->supplier->name,
                'description' => $bill->description,
                'owed' => $owed,
                'bill_id' => $bill->id,
            ];
            $total = $total->plus($owed);
        }
        yield ['supplier' => (string) __('payables.reports.total'), 'owed' => $total];
    }
}
