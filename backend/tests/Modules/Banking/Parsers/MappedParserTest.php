<?php

declare(strict_types=1);

use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\Parsers\MappedFormat;
use App\Modules\Banking\Parsers\MappedParser;
use App\Modules\Banking\Parsers\ParsedStatement;
use App\Modules\Banking\Parsers\StatementRefused;
use App\Platform\Files\XlsxBytes;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use Tests\Support\BankStatements;

/*
 * The generic statement reader (design 3.10 "Parsers", D44; plan F2): a CSV or the first sheet of an .xlsx read with a
 * saved column map. Every cell is data; nothing is guessed; what it cannot read is refused in words with its row.
 */

/**
 * Parses $content (CSV) with the fixtures' map and $changes over it.
 *
 * @param  array<string, mixed>  $changes
 */
function mpCsv(string $content, array $changes = []): ParsedStatement
{
    $path = tempnam(sys_get_temp_dir(), 'mp-');
    file_put_contents($path, $content);
    try {
        return (new MappedParser)->parse($path, 'text/csv', [...BankStatements::FORMAT, ...$changes]);
    } finally {
        @unlink($path);
    }
}

/** The refusal of $run, as its message. */
function mpRefused(Closure $run): string
{
    try {
        $run();
    } catch (StatementRefused $refused) {
        return $refused->message();
    }

    return '';
}

it('reads the fixture CSV: the period, both balances and each line', function (): void {
    $statement = mpCsv((string) file_get_contents(base_path('tests/Fixtures/statements/plain.csv')));

    expect($statement->from->toDateString())->toBe('2026-11-03')
        ->and($statement->to->toDateString())->toBe('2026-11-12')
        ->and($statement->balances?->opening)->toEqual(Money::ngultrum(10000))
        ->and($statement->balances?->openingSign)->toBe(BalanceSign::Credit)
        ->and($statement->balances?->closing)->toEqual(Money::ngultrum(11200))
        ->and($statement->lines)->toHaveCount(4)
        ->and($statement->lines[2]->out)->toEqual(Money::ngultrum(1200))
        ->and($statement->lines[2]->reference)->toBe('CHQ 000123')
        ->and($statement->lines[3]->description)->toBe('-REVERSAL of charge')
        ->and($statement->lines[3]->balance)->toEqual(Money::ngultrum(11200));
});

it('reads a semicolon CSV with a byte order mark, header names in any case and spacing, and skips blank rows', function (): void {
    $content = "\u{FEFF}Opening;100.00\nClosing;150.00\n  txn   DATE ;description;REFERENCE;Withdrawal;Deposit;Balance\n\n02/11/2026;Fee deposit;;;50.00;150.00\n;;;;;\n";
    $statement = mpCsv($content, ['delimiter' => ';']);

    expect($statement->lines)->toHaveCount(1)
        ->and($statement->lines[0]->in)->toEqual(Money::ngultrum(50))
        ->and($statement->balances?->closing)->toEqual(Money::ngultrum(150));
});

it('refuses a header naming a mapped column twice, a missing balance cell, text that is not UTF-8 and an unreadable file', function (): void {
    $header = "Opening,1.00\nClosing,1.00\nTxn Date,Description,Reference,Withdrawal,Deposit,Balance,Deposit\n02/11/2026,X,,,1.00,1.00,\n";
    expect(mpRefused(fn () => mpCsv($header)))->toBe('Row 3: The column Deposit appears more than once in this row.');

    $noClosing = "Opening,1.00\nClosing,\nTxn Date,Description,Reference,Withdrawal,Deposit,Balance\n02/11/2026,X,,,1.00,1.00\n";
    expect(mpRefused(fn () => mpCsv($noClosing)))->toBe('Row 2: The balance cell B2 is empty.');

    $latin1 = "Opening,1.00\nClosing,2.00\nTxn Date,Description,Reference,Withdrawal,Deposit,Balance\n02/11/2026,Caf\xE9,,,1.00,2.00\n";
    expect(mpRefused(fn () => mpCsv($latin1)))->toBe('Row 4: The cell in column B is not readable text. Save the file as UTF-8 CSV.');

    $path = tempnam(sys_get_temp_dir(), 'mp-');
    file_put_contents($path, 'not a workbook');
    expect(mpRefused(fn () => (new MappedParser)->parse($path, XlsxBytes::MIME, BankStatements::FORMAT)))->toBe('The file cannot be read as a CSV or Excel file.');
    @unlink($path);

    expect(mpRefused(fn () => mpCsv('', [])))->toBe('The file has no statement lines.')
        ->and(mpRefused(fn () => mpCsv("a\n", ['header_row' => 0])))->toBe("This bank account's statement format is not saved yet. Save it first.");
});

it('reads the fixture workbook: a date cell as its day, a text date with the format, numbers to the chhetrum', function (): void {
    $statement = (new MappedParser)->parse(base_path('tests/Fixtures/statements/plain.xlsx'), XlsxBytes::MIME, BankStatements::FORMAT);

    expect(array_map(fn ($line): string => $line->date->toDateString(), $statement->lines))->toBe(['2026-11-20', '2026-11-22', '2026-11-25'])
        ->and($statement->lines[1]->in)->toEqual(Money::chhetrum(1250))
        ->and($statement->lines[1]->description)->toBe('+Interest credit')
        ->and($statement->lines[2]->out)->toEqual(Money::chhetrum(51250))
        ->and($statement->balances?->opening)->toEqual(Money::ngultrum(11200));
});

it('reads each date format exactly and nothing else', function (string $format, string $text, ?string $day): void {
    expect(MappedParser::dateOf($text, $format)?->toDateString())->toBe($day);
})->with([
    ['d/m/Y', '05/01/2026', '2026-01-05'],
    ['d/m/Y', '5/1/2026', null],
    ['d/m/Y', '31/02/2026', null],
    ['d/m/Y', '05/01/2026 10:00', null],
    ['m/d/Y', '01/05/2026', '2026-01-05'],
    ['d M Y', '05 JAN 2026', '2026-01-05'],
    ['d-M-y', '05-Jan-26', '2026-01-05'],
    ['j/n/Y', '5/1/2026', '2026-01-05'],
    ['Y-m-d', '1999-12-31', null],
]);

it('keeps a column map field by field, and refuses what it cannot take', function (array $changes, string $refusal): void {
    try {
        MappedFormat::from([...BankStatements::FORMAT, ...$changes]);
        $got = '';
    } catch (FieldError $e) {
        $got = $e->field.'|'.$e->messageKey;
    }

    expect($got)->toBe($refusal);
})->with([
    'fine' => [[], ''],
    'no date column' => [['date' => ' '], 'date|banking.format.column_required'],
    'header row 0' => [['header_row' => 0], 'header_row|banking.format.header_row_invalid'],
    'header row past 50' => [['header_row' => '51'], 'header_row|banking.format.header_row_invalid'],
    'a date format not offered' => [['date_format' => 'Y'], 'date_format|banking.format.date_format_invalid'],
    'amount and two columns' => [['amount' => 'Amount'], 'amount|banking.format.amount_or_two'],
    'money in alone' => [['money_out' => ''], 'money_out|banking.format.amount_required'],
    'one column for two fields' => [['reference' => 'txn date'], 'reference|banking.format.column_twice'],
    'opening without closing' => [['closing' => null], 'closing|banking.format.balances_both'],
    'a bad cell' => [['opening' => ['row' => 1, 'col' => '1B']], 'opening|banking.format.cell_invalid'],
    'a bad separator' => [['delimiter' => '|'], 'delimiter|banking.format.delimiter_invalid'],
    'Cr and Dr not a yes or no' => [['cr_dr' => 'yes'], 'cr_dr|banking.format.cr_dr_invalid'],
]);
