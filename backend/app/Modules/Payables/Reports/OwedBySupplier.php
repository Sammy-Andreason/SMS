<?php

declare(strict_types=1);

namespace App\Modules\Payables\Reports;

use App\Modules\Payables\Queries\PayablesReportReads;
use App\Platform\Money\Money;
use App\Platform\Ui\Table\Column;

/**
 * Owed by supplier (design 8.1; plan E5, Review Focus 7): a row per supplier owed something on their approved bills
 * (BillReads, through BillOwed; an opening bill is owed as any), with how many bills, by name; the total; then
 * "Accounts payable in the ledger" (PartyBalances, every supplier) and the difference, which must be nothing. As of
 * today (as Fees' outstanding by class): what a bill owes is today's.
 */
final class OwedBySupplier extends PayablesReport
{
    public const string KEY = self::OWED_BY_SUPPLIER;

    public function period(array $params): string
    {
        return self::asOfToday();
    }

    public function columns(): array
    {
        return [
            Column::make('name', 'payables.reports.column.supplier'),
            Column::make('bills', 'payables.reports.column.bills'),
            Column::make('owed', 'payables.reports.column.owed'),
        ];
    }

    public function rows(array $params): iterable
    {
        /** @var array<string, array{name: string, bills: int, owed: Money}> $suppliers */
        $suppliers = [];
        foreach (app(PayablesReportReads::class)->owing() as ['bill' => $bill, 'owed' => $owed]) {
            $row = $suppliers[$bill->supplier_id] ?? ['name' => $bill->supplier->name, 'bills' => 0, 'owed' => Money::zero()];
            $suppliers[$bill->supplier_id] = ['name' => $row['name'], 'bills' => $row['bills'] + 1, 'owed' => $row['owed']->plus($owed)];
        }
        uasort($suppliers, fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        $total = Money::zero();
        foreach ($suppliers as $row) {
            yield $row;
            $total = $total->plus($row['owed']);
        }

        yield from self::tie($total, 'owed');
    }
}
