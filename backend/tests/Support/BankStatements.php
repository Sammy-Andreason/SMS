<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Banking\Actions\ImportStatement;
use App\Modules\Banking\Actions\SaveStatementFormat;
use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\BankStatementImport;
use App\Modules\Banking\Parsers\MappedParser;
use App\Modules\Banking\Parsers\StatementBalances;
use App\Modules\Banking\Support\OverlapConfirmation;
use App\Modules\Banking\Support\StatementPeriod;
use App\Platform\Money\Money;
use Illuminate\Http\UploadedFile;

/**
 * Bank statements for their tests (F2), in the current school as Banking::books() leaves it (the accountant signed
 * in, the bank 1100). The fixtures in tests/Fixtures/statements are invented: two balance rows (opening in B1,
 * closing in B2), the header on row 3 (Txn Date, Description, Reference, Withdrawal, Deposit, Balance), dates as
 * d/m/Y.
 */
final class BankStatements
{
    /** The column map the fixtures are written in. */
    public const array FORMAT = [
        'header_row' => 3,
        'date' => 'Txn Date',
        'date_format' => 'd/m/Y',
        'description' => 'Description',
        'reference' => 'Reference',
        'money_out' => 'Withdrawal',
        'money_in' => 'Deposit',
        'balance' => 'Balance',
        'opening' => ['row' => 1, 'col' => 'B'],
        'closing' => ['row' => 2, 'col' => 'B'],
    ];

    /** The details row of the bank with $code (1100 by default), made when missing. */
    public static function bank(string $code = '1100'): BankAccount
    {
        $ledger = LedgerChart::account($code)->id;

        return BankAccount::query()->where('ledger_account_id', $ledger)->firstOrFail();
    }

    /**
     * Saves $options (FORMAT by default, with $changes over it) as the bank's statement format.
     *
     * @param  array<string, mixed>  $changes
     */
    public static function format(array $changes = [], ?BankAccount $bank = null): BankAccount
    {
        return app(SaveStatementFormat::class)->handle($bank ?? self::bank(), MappedParser::KEY, [...self::FORMAT, ...$changes]);
    }

    /** A fixture as an upload. */
    public static function fixture(string $name): UploadedFile
    {
        return self::upload((string) file_get_contents(dirname(__DIR__).'/Fixtures/statements/'.$name), $name);
    }

    /** $content as an upload named $name. */
    public static function upload(string $content, string $name = 'statement.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    /**
     * Typed balances, in ngultrum or as Money; negative for overdrawn.
     */
    public static function balances(int|Money $opening, int|Money $closing): StatementBalances
    {
        $opening = $opening instanceof Money ? $opening : Money::ngultrum($opening);
        $closing = $closing instanceof Money ? $closing : Money::ngultrum($closing);

        return new StatementBalances($opening->abs(), BalanceSign::of($opening), $closing->abs(), BalanceSign::of($closing));
    }

    /**
     * Imports $file for the bank (1100 by default) as whoever is signed in; $overlapConfirmed is the form's tick
     * "these are new lines, import them": true ticks it for what the preview shows now (the file and the count).
     * $period is the period the accountant confirmed (the lines' first and last dates when null).
     */
    public static function import(UploadedFile $file, ?StatementBalances $balances = null, ?BankAccount $bank = null, bool|OverlapConfirmation $overlapConfirmed = false, ?StatementPeriod $period = null): BankStatement|BankStatementImport
    {
        $bank ??= self::bank();
        if ($overlapConfirmed === true) {
            $preview = app(ImportStatement::class)->preview($bank, $file, $balances, $period);
            $overlapConfirmed = new OverlapConfirmation($preview['sha256'], $preview['overlap']);
        }

        return app(ImportStatement::class)->handle($bank, $file, $balances, $overlapConfirmed === false ? null : $overlapConfirmed, $period);
    }

    /**
     * A CSV of the fixtures' header (row 1) and $lines (each date, description, reference, withdrawal, deposit), for
     * a format with no balance cells.
     *
     * @param  list<list<string>>  $lines
     */
    public static function csv(array $lines, string $header = 'Txn Date,Description,Reference,Withdrawal,Deposit'): string
    {
        $rows = [$header];
        foreach ($lines as $line) {
            $rows[] = implode(',', array_map(fn (string $cell): string => str_contains($cell, ',') ? '"'.$cell.'"' : $cell, $line));
        }

        return implode("\n", $rows)."\n";
    }

    /**
     * FORMAT for a CSV of csv(): the header on row 1, no balance column or cells.
     *
     * @return array<string, mixed>
     */
    public static function plainFormat(): array
    {
        return ['header_row' => 1, 'balance' => '', 'opening' => null, 'closing' => null];
    }
}
