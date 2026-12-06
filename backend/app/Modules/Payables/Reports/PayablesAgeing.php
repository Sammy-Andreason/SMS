<?php

declare(strict_types=1);

namespace App\Modules\Payables\Reports;

use App\Modules\Payables\Calculation\Ageing;
use App\Modules\Payables\Queries\PayablesReportReads;
use App\Platform\Money\Money;
use App\Platform\Ui\Table\Column;

/**
 * Payables ageing (design 8.1; plan E5): a row per supplier of what is owed on their approved bills (BillReads), by
 * how late each bill is on its due day (Calculation\Ageing: not due, 1 to 30, 31 to 60, 61 to 90 and over 90 days; an
 * opening bill by its own due day), then the total, accounts payable in the ledger and the difference, which must be
 * nothing. As of today.
 */
final class PayablesAgeing extends PayablesReport
{
    public const string KEY = self::AGEING;

    public function period(array $params): string
    {
        return self::asOfToday();
    }

    public function columns(): array
    {
        return [
            Column::make('name', 'payables.reports.column.supplier'),
            ...array_map(fn (string $bucket): Column => Column::make($bucket, 'payables.reports.column.age_'.$bucket), Ageing::buckets()),
            Column::make('owed', 'payables.reports.column.owed'),
        ];
    }

    public function rows(array $params): iterable
    {
        $today = self::today();
        $empty = array_fill_keys([...Ageing::buckets(), 'owed'], Money::zero());
        /** @var array<string, string> $names */
        $names = [];
        /** @var array<string, array<string, Money>> $figures */
        $figures = [];
        $totals = $empty;
        foreach (app(PayablesReportReads::class)->owing() as ['bill' => $bill, 'owed' => $owed]) {
            $names[$bill->supplier_id] = $bill->supplier->name;
            $row = $figures[$bill->supplier_id] ?? $empty;
            foreach ([Ageing::bucket($bill->due_on, $today), 'owed'] as $column) {
                $row[$column] = $row[$column]->plus($owed);
                $totals[$column] = $totals[$column]->plus($owed);
            }
            $figures[$bill->supplier_id] = $row;
        }
        uasort($names, strcasecmp(...));

        foreach ($names as $id => $name) {
            yield ['name' => $name, ...$figures[$id]];
        }
        [$total, $books, $difference] = OwedBySupplier::tie($totals['owed'], 'owed');
        yield [...$totals, ...$total];
        yield $books;
        yield $difference;
    }
}
