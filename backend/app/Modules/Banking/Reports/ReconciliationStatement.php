<?php

declare(strict_types=1);

namespace App\Modules\Banking\Reports;

use App\Modules\Banking\Calculation\ReconciliationFigures;
use App\Modules\Banking\Queries\ReconciliationReads;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Money\Money;
use App\Platform\Reporting\ReportDates;
use App\Platform\Ui\Table\Column;

/**
 * The bank reconciliation statement (design 8.1; plan F4, D52): for one bank as of a day, the balance in the books;
 * less each receipt not yet on the statement, add each payment not yet on it; the books adjusted; the balance on the
 * statement (Queries\ReconciliationReads::statementBalance(); none, and no difference, inside a gap between
 * statements); less its money in and add its money out not yet in the books, each listed, and the statement adjusted
 * when there are any; then the difference, which must be nothing.
 * Every figure as of the day (ReconciliationReads). Read only.
 */
final class ReconciliationStatement extends BankingReport
{
    public const string KEY = self::RECONCILIATION_STATEMENT;

    public function columns(): array
    {
        return [
            Column::make('item', 'banking.reports.column.item'),
            Column::make('date', 'banking.reports.column.date'),
            Column::make('reference', 'banking.reports.column.reference'),
            Column::make('amount', 'banking.reports.column.amount'),
        ];
    }

    public function rows(array $params): iterable
    {
        $chosen = self::bankAndDay($params);
        if ($chosen === null) {
            return;
        }
        [$bank, $asOf] = $chosen;
        $reads = app(ReconciliationReads::class);
        $items = $reads->items($bank, $asOf);
        // Null too inside a gap between statements: no statement covers the day (Phase F review m4).
        $statement = $reads->inGap($bank, $asOf) ? null : $reads->statementBalance($bank, $asOf);
        $figures = ReconciliationFigures::lines($reads->figures($bank, $asOf, $statement ?? Money::zero(), $items));

        yield self::figure('banking.reports.statement.books_balance', $figures['banking.reports.statement.books_balance']);
        foreach ([['side' => Side::Debit, 'heading' => 'banking.reports.statement.less_receipts'], ['side' => Side::Credit, 'heading' => 'banking.reports.statement.add_payments']] as $group) {
            $listed = array_values(array_filter($items['uncleared'], fn (array $item): bool => $item['line']->side === $group['side']));
            if ($listed !== []) {
                yield self::figure($group['heading'], null);
            }
            foreach ($listed as ['line' => $line, 'uncleared' => $uncleared]) {
                yield ['item' => $line->description, 'date' => ReportDates::dayText($line->entryDate), 'reference' => $line->journalNo, 'amount' => $uncleared];
            }
        }
        yield self::figure('banking.reports.statement.books_adjusted', $figures['banking.reports.statement.books_adjusted']);

        yield self::figure($statement === null ? 'banking.reports.statement.no_statement' : 'banking.reports.statement.statement_balance', $statement);
        foreach ([['in' => true, 'heading' => 'banking.reports.statement.less_statement_in'], ['in' => false, 'heading' => 'banking.reports.statement.add_statement_out']] as $group) {
            $listed = array_values(array_filter($items['unmatched'], fn (array $item): bool => $item['line']->money_in_amount->isPositive() === $group['in']));
            if ($listed !== []) {
                yield self::figure($group['heading'], null);
            }
            foreach ($listed as ['line' => $line, 'remaining' => $remaining]) {
                yield ['item' => $line->description, 'date' => ReportDates::dayText($line->txn_date), 'reference' => $line->reference ?? '', 'amount' => $remaining];
            }
        }
        if ($items['unmatched'] !== []) {
            yield self::figure('banking.reports.statement.statement_adjusted', $figures['banking.reports.statement.statement_adjusted']);
        }

        yield self::figure('banking.reports.statement.difference', $statement === null ? null : $figures['banking.reports.statement.difference']);
    }

    /**
     * A row of the statement's own: its words, and its figure ($amount; none for a heading).
     *
     * @return array{item: string, date: string, reference: string, amount: Money|null}
     */
    private static function figure(string $key, ?Money $amount): array
    {
        return ['item' => (string) __($key), 'date' => '', 'reference' => '', 'amount' => $amount];
    }
}
