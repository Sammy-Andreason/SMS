<?php

declare(strict_types=1);

namespace App\Modules\Payables\Reports;

use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\Queries\PayablesReportReads;
use App\Platform\Money\Money;
use App\Platform\Ui\Table\Column;

/**
 * Expenses by supplier (design 8.1; plan E5): over a range (`from`, `to`; this month to today by default), a row per
 * supplier whose bills were approved in it (by entry date), by name: how many bills, what they charged (a bill since
 * voided too), what voids gave back (by the reversal's day) and the net; then the total. Opening bills are left out:
 * they are no expense of these books.
 */
final class ExpensesBySupplier extends PayablesReport
{
    public const string KEY = self::EXPENSES_BY_SUPPLIER;

    public function period(array $params): string
    {
        return self::rangeText(...self::range($params));
    }

    public function columns(): array
    {
        return [
            Column::make('name', 'payables.reports.column.supplier'),
            Column::make('bills', 'payables.reports.column.bills'),
            Column::make('charged', 'payables.reports.column.charged'),
            Column::make('voided', 'payables.reports.column.voided'),
            Column::make('net', 'payables.reports.column.net'),
        ];
    }

    public function rows(array $params): iterable
    {
        [$from, $to] = self::range($params);
        $groups = app(PayablesReportReads::class)->expenses($from, $to, 'supplier');
        $names = [];
        foreach ($groups === [] ? [] : Supplier::query()->whereKey(array_keys($groups))->get(['id', 'name']) as $supplier) {
            $names[$supplier->id] = $supplier->name;
        }
        uksort($groups, fn (string $a, string $b): int => strcasecmp($names[$a] ?? $a, $names[$b] ?? $b));

        $charged = Money::zero();
        $voided = Money::zero();
        foreach ($groups as $supplierId => $group) {
            yield [
                'name' => $names[(string) $supplierId] ?? (string) $supplierId,
                'bills' => $group['bills'],
                'charged' => $group['charged'],
                'voided' => $group['voided'],
                'net' => $group['charged']->minusAllowingNegative($group['voided']),
            ];
            $charged = $charged->plus($group['charged']);
            $voided = $voided->plus($group['voided']);
        }
        yield ['name' => (string) __('payables.reports.total'), 'charged' => $charged, 'voided' => $voided, 'net' => $charged->minusAllowingNegative($voided)];
    }
}
