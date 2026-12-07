<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\EnsureBankAccounts;
use App\Modules\Banking\Actions\MatchByHand;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Banking\Models\BankStatementLine;
use App\Platform\Money\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\Banking;
use Tests\Support\BankMatches;
use Tests\Support\BillRace;
use Tests\Support\LedgerChart;
use Tests\Support\RaceHolder;

/*
 * Two people matching the same statement line at the same moment (plan F3a; design 5.5 "two people match the same
 * line"; Review Focus 3), on two real connections: the other side is a RaceHolder that holds the bank's details row
 * FOR UPDATE, as every matching Action takes it first (EnsureBankAccounts::lockOne), and matches the whole line,
 * holding until it commits. The match here waits on the row, then finds the line matched: refused, nothing written.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-20 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('two people matching the same line at once match it once', function (): void {
    BillRace::run(function (BillRace $r): void {
        app(EnsureBankAccounts::class)->handle();
        $first = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 3_000, on: '2026-11-11')->id)->id;
        $second = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 3_000, on: '2026-11-12')->id)->id;
        $line = BankMatches::line(3_000);

        $holder = RaceHolder::start('banking_match_holder', <<<'PHP'
            $pdo->prepare('select id from bank_accounts where id = ? for update')->execute([$c['bank']]);
            $pdo->prepare("insert into bank_matches (id, school_id, bank_statement_line_id, bank_account_id, ledger_account_id, side, journal_line_id, amount, method, status, confirmed_by_user_id, confirmed_at, created_at, updated_at) values (?, ?, ?, ?, ?, 'debit', ?, 300000, 'manual', 'confirmed', ?, now(), now(), now())")
                ->execute([$c['match'], $c['school'], $c['line'], $c['bank'], $c['ledger'], $c['journal_line'], $c['user']]);
            echo 'matched';
            PHP, [
            'school' => $r->school->id, 'bank' => $line->bank_account_id, 'ledger' => LedgerChart::account('1100')->id,
            'line' => $line->id, 'journal_line' => $first, 'match' => (string) Str::uuid7(), 'user' => $r->other->id,
        ]);

        $started = microtime(true);
        $refused = refusedWith(fn () => app(MatchByHand::class)->handle($line, [$second => Money::ngultrum(3_000)]));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('matched')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refused)->toBe('amount|banking.match.over_line')
            ->and(BankMatch::query()->count())->toBe(1)
            ->and(BankMatch::query()->sole()->journal_line_id)->toBe($first);
    });
});

/**
 * The holder's raw match of the whole of $c['journal_line'] to $c['line'], written past the Actions: it takes no lock
 * itself, so only the triggers hold it (the bank row FOR UPDATE, then the journal line's lock).
 */
function rawWholeMatchHolder(BillRace $r, BankStatementLine $line, string $journalLine): RaceHolder
{
    return RaceHolder::start('banking_match_raw_holder', <<<'PHP'
        $pdo->prepare("insert into bank_matches (id, school_id, bank_statement_line_id, bank_account_id, ledger_account_id, side, journal_line_id, amount, method, status, confirmed_by_user_id, confirmed_at, created_at, updated_at) values (?, ?, ?, ?, ?, 'debit', ?, 300000, 'manual', 'confirmed', ?, now(), now(), now())")
            ->execute([$c['match'], $c['school'], $c['line'], $c['bank'], $c['ledger'], $c['journal_line'], $c['user']]);
        echo 'matched';
        PHP, [
        'school' => $r->school->id, 'bank' => $line->bank_account_id, 'ledger' => LedgerChart::account('1100')->id,
        'line' => $line->id, 'journal_line' => $journalLine, 'match' => (string) Str::uuid7(), 'user' => $r->other->id,
    ]);
}

it('two statement lines matched at once to one journal line take no more than it', function (): void {
    BillRace::run(function (BillRace $r): void {
        app(EnsureBankAccounts::class)->handle();
        $receipt = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 3_000, on: '2026-11-11')->id)->id;
        $first = BankMatches::line(3_000);
        $second = BankMatches::line(1_000);

        $holder = rawWholeMatchHolder($r, $first, $receipt);
        $started = microtime(true);
        $refused = refusedWith(fn () => app(MatchByHand::class)->handle($second, [$receipt => Money::ngultrum(1_000)]));

        expect($holder->output())->toBe('matched')
            ->and(microtime(true) - $started)->toBeGreaterThan(0.5)
            ->and($refused)->toBe('amount|banking.match.over_entry')
            ->and(BankMatch::query()->sole()->bank_statement_line_id)->toBe($first->id);
    });
});

it('two raw matches at once onto one journal line are held to it by the triggers alone', function (): void {
    BillRace::run(function (BillRace $r): void {
        app(EnsureBankAccounts::class)->handle();
        $receipt = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 3_000, on: '2026-11-11')->id)->id;
        $first = BankMatches::line(3_000);
        $second = BankMatches::line(1_000);

        $holder = rawWholeMatchHolder($r, $first, $receipt);
        expectViolation(fn () => BankMatches::raw($second, $receipt, 1_000), 'bank_matches_within_journal_line');

        expect($holder->output())->toBe('matched')
            ->and(BankMatch::query()->sole()->bank_statement_line_id)->toBe($first->id);
    });
});
