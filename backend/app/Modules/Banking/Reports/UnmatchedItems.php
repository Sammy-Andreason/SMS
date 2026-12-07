<?php

declare(strict_types=1);

namespace App\Modules\Banking\Reports;

use App\Modules\Banking\Queries\ReconciliationReads;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Reporting\ReportDates;
use App\Platform\Ui\Table\Column;

/**
 * The items not yet matched (design 8.1; plan F4): for one bank as of a day, the statement lines not yet in the books
 * (earliest first), then the entries in the books not yet on the statement (in posting order), each with what is left
 * of it, money in or money out (Queries\ReconciliationReads::items(), as the reconciliation statement lists them); then
 * the statement lines dated up to the day set aside (review I-4: out of the figures, listed so the principal sees every
 * one), each with why. Read only.
 */
final class UnmatchedItems extends BankingReport
{
    public const string KEY = self::UNMATCHED_ITEMS;

    public function columns(): array
    {
        return [
            Column::make('side', 'banking.reports.column.side'),
            Column::make('date', 'banking.reports.column.date'),
            Column::make('reference', 'banking.reports.column.reference'),
            Column::make('description', 'banking.reports.column.description'),
            Column::make('money_in', 'banking.reports.column.money_in'),
            Column::make('money_out', 'banking.reports.column.money_out'),
        ];
    }

    public function rows(array $params): iterable
    {
        $chosen = self::bankAndDay($params);
        if ($chosen === null) {
            return;
        }
        [$bank, $asOf] = $chosen;
        $items = app(ReconciliationReads::class)->items($bank, $asOf);
        $statement = (string) __('banking.reports.side.statement');
        $books = (string) __('banking.reports.side.books');

        foreach ($items['unmatched'] as ['line' => $line, 'remaining' => $remaining]) {
            $in = $line->money_in_amount->isPositive();
            yield ['side' => $statement, 'date' => ReportDates::dayText($line->txn_date), 'reference' => $line->reference ?? '', 'description' => $line->description, 'money_in' => $in ? $remaining : null, 'money_out' => $in ? null : $remaining];
        }
        foreach ($items['uncleared'] as ['line' => $line, 'uncleared' => $uncleared]) {
            $in = $line->side === Side::Debit;
            yield ['side' => $books, 'date' => ReportDates::dayText($line->entryDate), 'reference' => $line->journalNo, 'description' => $line->description, 'money_in' => $in ? $uncleared : null, 'money_out' => $in ? null : $uncleared];
        }
        $setAside = (string) __('banking.reports.side.set_aside');
        foreach (app(ReconciliationReads::class)->setAside($bank, $asOf) as ['line' => $line, 'aside' => $aside]) {
            $in = $line->money_in_amount->isPositive();
            yield [
                'side' => $setAside, 'date' => ReportDates::dayText($line->txn_date), 'reference' => $line->reference ?? '',
                'description' => (string) __('banking.reports.set_aside_description', ['description' => $line->description, 'reason' => $aside->reason]),
                'money_in' => $in ? $line->money_in_amount : null, 'money_out' => $in ? null : $line->money_out_amount,
            ];
        }
    }
}
