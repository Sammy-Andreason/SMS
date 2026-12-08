<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Modules\Banking\Actions\CompleteReconciliation;
use App\Modules\Banking\Actions\ConfirmMatch;
use App\Modules\Banking\Actions\ImportStatement;
use App\Modules\Banking\Actions\RunMatcher;
use App\Modules\Banking\Actions\SaveStatementFormat;
use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\MatchStatus;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Banking\Parsers\MappedParser;
use App\Modules\Banking\Parsers\StatementBalances;
use App\Modules\Banking\Support\StatementPeriod;
use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\MoneyLine;
use App\Modules\Ledger\Contracts\MoneyLines;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Contracts\SourceReferences;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;

/**
 * The demo's bank statements (accounting plan G6), in the current school as its accountant: one statement a month for
 * each of the two banks, built from the books (every money line on the bank but the opening journal's, its reference
 * the document's own reference), so the matcher takes most lines by their reference at once and proposes the bank
 * charges and interest by amount and date, which are then confirmed. The latest month's statements also carry a few
 * lines the books do not hold, left unmatched for the accountant. The months to close are reconciled at their last
 * day. A CSV with the column map saved once per bank (D44); the balances are typed.
 */
final readonly class DemoStatements
{
    /** The column map the demo's statements are written in (header on row 1, no balance column). */
    public const array FORMAT = [
        'header_row' => 1,
        'date' => 'Txn Date',
        'date_format' => 'd/m/Y',
        'description' => 'Description',
        'reference' => 'Reference',
        'money_out' => 'Withdrawal',
        'money_in' => 'Deposit',
        'balance' => '',
        'opening' => null,
        'closing' => null,
    ];

    private const array BANKS = ['1100', '1110'];

    /**
     * @param  list<array{string, int, int, string}>  $unmatched  the latest month's lines the books do not hold: bank code, money in, money out, description (ngultrum)
     * @param  array<string, string>  $accounts  account code => id
     */
    public function __construct(private array $unmatched, private array $accounts, private CarbonImmutable $today) {}

    /**
     * Each bank's statements from the switch-over month to today, matched; then each of $closable reconciled at its
     * last day.
     *
     * @param  list<CarbonImmutable>  $closable
     */
    public function seed(CarbonImmutable $switchOver, array $closable): void
    {
        foreach (self::BANKS as $code) {
            $accountId = $this->accounts[$code];
            $bank = app(SaveStatementFormat::class)->handle(BankAccount::query()->where('ledger_account_id', $accountId)->sole(), MappedParser::KEY, self::FORMAT);
            for ($month = $switchOver->startOfMonth(); $month->lte($this->today); $month = $month->addMonthNoOverflow()) {
                $this->import($bank, $code, $month);
            }

            // The import queues the matcher (it runs at once with the sync queue); run it here as the accountant would.
            app(RunMatcher::class)->handle($bank);
            $proposed = BankMatch::query()->where('bank_account_id', $bank->id)->where('status', MatchStatus::Proposed)->whereNull('voided_at')->orderBy('id')->get();
            foreach ($proposed as $match) {
                app(ConfirmMatch::class)->handle($match);
            }

            foreach ($closable as $month) {
                app(CompleteReconciliation::class)->handle($bank, $month->endOfMonth()->startOfDay());
            }
        }
    }

    /** The bank's statement for $month, to its last day or today. */
    private function import(BankAccount $bank, string $code, CarbonImmutable $month): void
    {
        $end = $month->endOfMonth()->startOfDay();
        $to = $end->gt($this->today) ? $this->today : $end;
        $lines = array_values(array_filter(app(MoneyLines::class)->on($bank->ledger_account_id, $month, $to), fn (MoneyLine $line): bool => ! $line->opening));
        $references = $this->references($lines);

        $rows = [];
        $movement = 0;
        foreach ($lines as $line) {
            $in = $line->side === Side::Debit;
            $rows[] = [$line->entryDate->format('d/m/Y'), $line->description, $references[$line->sourceType][$line->sourceId] ?? '', $in ? '' : self::amount($line->amount), $in ? self::amount($line->amount) : ''];
            $movement += ($in ? 1 : -1) * $line->amount->chhetrum;
        }
        // The latest month: lines the books do not hold yet.
        $extra = 0;
        if ($to->equalTo($this->today)) {
            foreach ($this->unmatched as [$bankCode, $in, $out, $description]) {
                if ($bankCode === $code) {
                    $rows[] = [$this->today->format('d/m/Y'), $description, '', $out > 0 ? self::amount(Money::ngultrum($out)) : '', $in > 0 ? self::amount(Money::ngultrum($in)) : ''];
                    $extra += ($in - $out) * 100;
                }
            }
        }

        $closing = app(AccountTotals::class)->balance($bank->ledger_account_id, $to)->chhetrum + $extra;
        $opening = $closing - $movement - $extra;
        [$opening, $closing] = [Money::chhetrum($opening), Money::chhetrum($closing)];
        app(ImportStatement::class)->handle($bank, self::csv($rows, "{$code}-{$month->format('Y-m')}.csv"),
            new StatementBalances($opening->abs(), BalanceSign::of($opening), $closing->abs(), BalanceSign::of($closing)), null, new StatementPeriod($month, $to));
    }

    /**
     * The reference of each line's document, as the bank prints it, by source type and id.
     *
     * @param  list<MoneyLine>  $lines
     * @return array<string, array<string, string>>
     */
    private function references(array $lines): array
    {
        $idsByType = [];
        foreach ($lines as $line) {
            $idsByType[$line->sourceType][] = $line->sourceId;
        }
        $keys = [];
        foreach ($idsByType === [] ? [] : app()->tagged(SourceReferences::TAG) as $references) {
            if ($references instanceof SourceReferences) {
                $keys = array_replace_recursive($keys, $references->referenceKeys($idsByType));
            }
        }

        return $keys;
    }

    /** @param list<list<string>> $rows */
    private static function csv(array $rows, string $name): UploadedFile
    {
        $out = ['Txn Date,Description,Reference,Withdrawal,Deposit'];
        foreach ($rows as $row) {
            $out[] = implode(',', array_map(fn (string $cell): string => str_contains($cell, ',') || str_contains($cell, '"') ? '"'.str_replace('"', '""', $cell).'"' : $cell, $row));
        }

        return UploadedFile::fake()->createWithContent($name, implode("\n", $out)."\n");
    }

    private static function amount(Money $amount): string
    {
        return number_format($amount->chhetrum / 100, 2, '.', '');
    }
}
