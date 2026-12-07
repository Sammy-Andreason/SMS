<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Ledger\Contracts\MoneyLine;
use App\Modules\Ledger\Contracts\MoneyLines;
use App\Platform\Money\Money;
use App\Platform\Support\ReferenceKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Statement lines and matches for the matching tests (F3a), in the current school as Banking::books() leaves it (the
 * bank 1100 with its details row, the accountant signed in). Lines made here come by the factories, so no import (and
 * no matcher run) is behind them.
 */
final class BankMatches
{
    /**
     * A statement line on the bank with $code: Nu. $in money in, or Nu. $out money out, on $date, with $reference, saying
     * $description.
     */
    public static function line(int $in, int $out = 0, string $date = '2026-11-12', ?string $reference = null, string $code = '1100', string $description = 'Deposit'): BankStatementLine
    {
        $bank = BankStatements::bank($code);
        $statement = BankStatement::factory()->create(['bank_account_id' => $bank->id, 'period_from' => $date, 'period_to' => $date]);

        return BankStatementLine::factory()->create([
            'bank_statement_id' => $statement->id,
            'bank_account_id' => $bank->id,
            'txn_date' => $date,
            'description' => $description,
            'reference' => $reference,
            'reference_key' => ReferenceKey::of($reference),
            'money_in_amount' => Money::ngultrum($in),
            'money_out_amount' => Money::ngultrum($out),
        ]);
    }

    /**
     * One statement of the bank with $code for $from to $to, opening at Nu. $opening and closing at Nu. $closing
     * (negative for overdrawn), with $lines (each [money in, money out, date, reference]), by the factories (plan F4).
     *
     * @param  list<array{0: int, 1: int, 2: string, 3?: string|null}>  $lines
     * @return array{0: BankStatement, 1: list<BankStatementLine>}
     */
    public static function statement(string $from, string $to, int $closing, array $lines = [], int $opening = 0, string $code = '1100'): array
    {
        $bank = BankStatements::bank($code);
        $statement = BankStatement::factory()->create([
            'bank_account_id' => $bank->id, 'period_from' => $from, 'period_to' => $to,
            'opening_balance_amount' => Money::ngultrum(abs($opening)), 'opening_sign' => BalanceSign::of(Money::ngultrum($opening)),
            'closing_balance_amount' => Money::ngultrum(abs($closing)), 'closing_sign' => BalanceSign::of(Money::ngultrum($closing)),
            'line_count' => max(1, count($lines)), 'new_line_count' => count($lines),
        ]);
        $made = [];
        foreach ($lines as $i => $line) {
            $made[] = BankStatementLine::factory()->create([
                'bank_statement_id' => $statement->id,
                'bank_account_id' => $bank->id,
                'line_no' => $i + 1,
                'txn_date' => $line[2],
                'description' => $line[0] > 0 ? 'Deposit' : 'Withdrawal',
                'reference' => $line[3] ?? null,
                'reference_key' => ReferenceKey::of($line[3] ?? null),
                'money_in_amount' => Money::ngultrum($line[0]),
                'money_out_amount' => Money::ngultrum($line[1]),
            ]);
        }

        return [$statement, $made];
    }

    /**
     * The money lines on the bank with $code (1100 by default), in posting order.
     *
     * @return list<MoneyLine>
     */
    public static function ledgerLines(string $code = '1100'): array
    {
        return app(MoneyLines::class)->on(LedgerChart::account($code)->id, null, CarbonImmutable::parse('2027-12-31'));
    }

    /** The money line on the bank (1100 by default) of the journal posted for $sourceId under $event. */
    public static function ledgerLine(string $sourceId, string $event = 'recorded', string $code = '1100'): MoneyLine
    {
        $found = array_values(array_filter(self::ledgerLines($code), fn (MoneyLine $line): bool => $line->sourceId === $sourceId && $line->sourceEvent === $event));

        return count($found) === 1 ? $found[0] : throw new \LogicException("No one money line of {$sourceId} {$event}.");
    }

    /**
     * A match row written past the Actions, as sms_app: Nu. $ngultrum of $line against the journal line $journalLineId,
     * with the bank, ledger account and side the line gives, unless $changes says otherwise.
     *
     * @param  array<string, mixed>  $changes
     */
    public static function raw(BankStatementLine $line, string $journalLineId, int $ngultrum, array $changes = []): string
    {
        $id = (string) Str::uuid7();
        $bank = BankStatements::bank();
        DB::table('bank_matches')->insert([
            'id' => $id, 'school_id' => $line->school_id, 'bank_statement_line_id' => $line->id, 'bank_account_id' => $line->bank_account_id,
            'ledger_account_id' => $bank->ledger_account_id, 'side' => $line->money_in_amount->isPositive() ? 'debit' : 'credit',
            'journal_line_id' => $journalLineId, 'amount' => $ngultrum * 100, 'method' => 'manual', 'status' => 'confirmed',
            'confirmed_by_user_id' => auth()->id(), 'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ...$changes,
        ]);

        return $id;
    }
}
