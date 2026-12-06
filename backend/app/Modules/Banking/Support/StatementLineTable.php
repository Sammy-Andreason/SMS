<?php

declare(strict_types=1);

namespace App\Modules\Banking\Support;

use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\Parsers\ParsedLine;
use App\Platform\Reporting\ReportDates;
use App\Platform\Ui\Table\Column;

/**
 * Statement lines as the kit's report table shows them, the same on the format's try, the import preview and a
 * statement's page: the date, what it says, the reference, money in, money out and the running balance (signed), and
 * on the preview whether the line is new or already imported.
 */
final class StatementLineTable
{
    /** @return list<Column> */
    public static function columns(bool $withState = false): array
    {
        return [
            Column::make('date', 'banking.line.date'),
            Column::make('description', 'banking.line.description'),
            Column::make('reference', 'banking.line.reference'),
            Column::make('in', 'banking.line.in'),
            Column::make('out', 'banking.line.out'),
            Column::make('balance', 'banking.line.balance'),
            ...($withState ? [Column::make('state', 'banking.line.state')] : []),
        ];
    }

    /**
     * A line as read from a file; with $known, whether it was already imported.
     *
     * @return array<string, mixed>
     */
    public static function read(ParsedLine $line, ?bool $known = null): array
    {
        return [
            'date' => ReportDates::dayText($line->date),
            'description' => $line->description,
            'reference' => $line->reference,
            'in' => $line->in->isZero() ? null : $line->in,
            'out' => $line->out->isZero() ? null : $line->out,
            'balance' => $line->balance,
            'state' => $known === null ? null : (string) __($known ? 'banking.statement.line_known' : 'banking.statement.line_new'),
        ];
    }

    /**
     * A line as imported.
     *
     * @return array<string, mixed>
     */
    public static function imported(BankStatementLine $line): array
    {
        return [
            'date' => ReportDates::dayText($line->txn_date),
            'description' => $line->description,
            'reference' => $line->reference,
            'in' => $line->money_in_amount->isZero() ? null : $line->money_in_amount,
            'out' => $line->money_out_amount->isZero() ? null : $line->money_out_amount,
            'balance' => $line->balance_amount === null || $line->balance_sign === null ? null : $line->balance_sign->signed($line->balance_amount),
        ];
    }
}
