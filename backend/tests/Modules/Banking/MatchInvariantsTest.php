<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\VoidTransfer;
use App\Modules\Banking\Models\BankAccount;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\BankMatches;
use Tests\Support\BankStatements;
use Tests\Support\LedgerChart;

/*
 * What the database holds of a match whatever writes it (plan F3a, A4; design 5.2 "a statement line and a journal line
 * are not over-matched"; Review Focus 3), tried as sms_app, the app's own role. Banking's own trigger
 * (bank_matches_within) keeps a line's unvoided matches within its amount, on its bank, its bank's ledger account and
 * its direction; the Ledger's (bank_matches_within_journal_line, MoneyLineGuard) keeps them on a journal line of the
 * same school, on that account and side, within its amount (a cancelled one too: a bounced cheque, F3b). Neither ever reaches another school. A
 * match is frozen from its insert: a proposal may move to confirmed, the void columns are set once, nothing else.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-20 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('a line cannot be over-matched', function (): void {
    Banking::books();
    $first = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 3_000, on: '2026-11-11')->id)->id;
    $second = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 3_000, on: '2026-11-12')->id)->id;
    $line = BankMatches::line(5_000);

    BankMatches::raw($line, $first, 3_000);
    expectViolation(fn () => BankMatches::raw($line, $second, 3_000), 'bank_matches_within');
    BankMatches::raw($line, $second, 2_000);

    // A journal line is not matched beyond its amount either, across statement lines.
    expectViolation(fn () => BankMatches::raw(BankMatches::line(5_000), $second, 1_001), 'bank_matches_within_journal_line');
    BankMatches::raw(BankMatches::line(1_000), $second, 1_000);

    // One pair is matched once while it stands.
    expectViolation(fn () => BankMatches::raw($line, $first, 1), 'bank_matches_line_once');
});

it('a voided match frees both sides', function (): void {
    Banking::books();
    $receipt = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 3_000, on: '2026-11-11')->id)->id;
    $line = BankMatches::line(3_000);
    $match = BankMatches::raw($line, $receipt, 3_000);

    DB::table('bank_matches')->where('id', $match)->update(['voided_at' => now(), 'voided_by_user_id' => auth()->id(), 'void_reason' => 'Wrong receipt']);

    BankMatches::raw($line, $receipt, 3_000);
    expect(DB::table('bank_matches')->whereNull('voided_at')->count())->toBe(1);
});

it('a match goes the way of its line, on its bank and its journal line\'s account and side', function (): void {
    Banking::books();
    $in = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 3_000, on: '2026-11-11')->id)->id;
    $cashSide = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 2_000, on: '2026-11-11')->id, code: '1010')->id;
    $line = BankMatches::line(3_000);

    // Money in is a debit on the bank; a credit match of it is refused, on either trigger.
    expectViolation(fn () => BankMatches::raw($line, $in, 3_000, ['side' => 'credit']), 'bank_matches_within');
    // Another ledger account than the bank's, another journal line's account.
    expectViolation(fn () => BankMatches::raw($line, $in, 3_000, ['ledger_account_id' => LedgerChart::account('1010')->id]), 'bank_matches_within');
    expectViolation(fn () => BankMatches::raw($line, $cashSide, 2_000), 'bank_matches_within_journal_line');
    // A money out line against a debit on the bank.
    expectViolation(fn () => BankMatches::raw(BankMatches::line(0, 3_000), $in, 3_000), 'bank_matches_within_journal_line');
    // A journal line that is not there.
    expectViolation(fn () => BankMatches::raw($line, (string) Str::uuid7(), 3_000), 'bank_matches_within_journal_line');
    // Another bank's details row than the line's.
    $other = BankAccount::factory()->create();
    expect(fn () => DB::transaction(fn () => BankMatches::raw($line, $in, 3_000, ['bank_account_id' => $other->id])))->toThrow(QueryException::class);
    expect(DB::table('bank_matches')->count())->toBe(0);
});

it('a journal line of a voided document may be matched (a bounced cheque), still on its account and side, within its amount, in its school', function (): void {
    [$ours] = Banking::books();
    $transfer = Banking::transfer('1010', '1100', 3_000, on: '2026-11-11');
    $receipt = BankMatches::ledgerLine($transfer->id)->id;
    $cashSide = BankMatches::ledgerLine($transfer->id, code: '1010')->id;
    app(VoidTransfer::class)->handle($transfer, 'The cheque bounced');
    $reversal = BankMatches::ledgerLine($transfer->id, 'voided')->id;

    // Over its amount, on the cash side, the wrong way: refused as for any line.
    expectViolation(fn () => BankMatches::raw(BankMatches::line(5_000), $receipt, 3_001), 'bank_matches_within_journal_line');
    expectViolation(fn () => BankMatches::raw(BankMatches::line(3_000), $cashSide, 3_000), 'bank_matches_within_journal_line');
    expectViolation(fn () => BankMatches::raw(BankMatches::line(3_000), $reversal, 3_000), 'bank_matches_within_journal_line');

    // The deposit to the receipt, the bounce to its reversal.
    BankMatches::raw(BankMatches::line(3_000), $receipt, 3_000);
    BankMatches::raw(BankMatches::line(0, 3_000), $reversal, 3_000);
    expect(DB::table('bank_matches')->count())->toBe(2);
    expectViolation(fn () => BankMatches::raw(BankMatches::line(0, 3_000), $reversal, 1), 'bank_matches_within_journal_line');

    // Another school never reaches our cancelled lines.
    Banking::books();
    expectViolation(fn () => BankMatches::raw(BankMatches::line(0, 3_000), $reversal, 1), 'bank_matches_within_journal_line');
    app(CurrentSchool::class)->clear();
    ActsInSchool::as($ours);
});

it('never reaches another school\'s journal line or statement line', function (): void {
    [$ours] = Banking::books();
    $ourReceipt = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 3_000, on: '2026-11-11')->id)->id;
    $ourLine = BankMatches::line(3_000);

    [$theirs] = Banking::books();
    $theirReceipt = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 3_000, on: '2026-11-11')->id)->id;
    $theirLine = BankMatches::line(3_000);

    // In their school: our journal line is not theirs to match, nor our statement line.
    expectViolation(fn () => BankMatches::raw($theirLine, $ourReceipt, 3_000), 'bank_matches_within_journal_line');
    expect(fn () => DB::transaction(fn () => BankMatches::raw($ourLine, $theirReceipt, 3_000, ['school_id' => $theirs->id, 'bank_account_id' => BankStatements::bank()->id])))->toThrow(QueryException::class);

    // A row claiming our school is refused in theirs.
    expect(fn () => DB::transaction(fn () => BankMatches::raw($ourLine, $ourReceipt, 3_000)))->toThrow(QueryException::class);

    // Back in ours: their journal line is not ours.
    app(CurrentSchool::class)->clear();
    ActsInSchool::as($ours);
    expectViolation(fn () => BankMatches::raw($ourLine, $theirReceipt, 3_000), 'bank_matches_within_journal_line');
    expect(DB::table('bank_matches')->count())->toBe(0);
});

it('a match is frozen: a proposal may be confirmed, a void is set once, nothing else moves', function (): void {
    Banking::books();
    $receipt = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 3_000, on: '2026-11-11')->id)->id;
    $proposal = BankMatches::raw(BankMatches::line(3_000), $receipt, 3_000, ['method' => 'auto_amount', 'status' => 'proposed', 'confirmed_by_user_id' => null, 'confirmed_at' => null]);
    $row = fn () => DB::table('bank_matches')->where('id', $proposal);

    foreach (['amount' => 100, 'journal_line_id' => (string) Str::uuid7(), 'side' => 'credit'] as $column => $value) {
        expectViolation(fn () => $row()->update([$column => $value]), 'bank_matches_freeze');
    }
    $row()->update(['status' => 'confirmed', 'confirmed_by_user_id' => auth()->id(), 'confirmed_at' => now()]);
    // Confirmed is where a match stays.
    expectViolation(fn () => $row()->update(['status' => 'proposed', 'confirmed_by_user_id' => null, 'confirmed_at' => null]), 'bank_matches_freeze');
    expectViolation(fn () => $row()->update(['confirmed_at' => now()->addMinute()]), 'bank_matches_freeze');
    expectViolation(fn () => $row()->update(['method' => 'manual']), 'bank_matches_freeze');

    $row()->update(['voided_at' => now(), 'voided_by_user_id' => auth()->id(), 'void_reason' => 'Wrong receipt']);
    expectViolation(fn () => $row()->update(['void_reason' => 'Another']), 'bank_matches_freeze');
    expect(fn () => DB::transaction(fn () => $row()->delete()))->toThrow(QueryException::class);

    // A void is whole; a confirmation is whole and never after a void.
    expectViolation(fn () => BankMatches::raw(BankMatches::line(3_000), $receipt, 1, ['voided_at' => now()]), 'bank_matches_void_complete');
    expectViolation(fn () => BankMatches::raw(BankMatches::line(3_000), $receipt, 1, ['confirmed_at' => null]), 'bank_matches_confirmed_complete');
    expectViolation(fn () => BankMatches::raw(BankMatches::line(3_000), $receipt, 1, ['status' => 'proposed']), 'bank_matches_confirmed_complete');
    expectViolation(fn () => BankMatches::raw(BankMatches::line(3_000), $receipt, 1, ['method' => 'manual', 'status' => 'proposed', 'confirmed_by_user_id' => null, 'confirmed_at' => null]), 'bank_matches_proposed_by_amount');
    expectViolation(fn () => BankMatches::raw(BankMatches::line(3_000), $receipt, 1, ['method' => 'manual', 'confirmed_by_user_id' => null]), 'bank_matches_confirmed_by_person');
});

it('a voided match keeps the status it had (review minor 4)', function (): void {
    Banking::books();
    $receipt = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 3_000, on: '2026-11-11')->id)->id;
    $proposal = BankMatches::raw(BankMatches::line(3_000), $receipt, 3_000, ['method' => 'auto_amount', 'status' => 'proposed', 'confirmed_by_user_id' => null, 'confirmed_at' => null]);
    $row = fn () => DB::table('bank_matches')->where('id', $proposal);
    $row()->update(['voided_at' => now(), 'voided_by_user_id' => auth()->id(), 'void_reason' => 'Not this one']);

    // A proposal turned down is never confirmed afterwards, even back-dated.
    expectViolation(fn () => $row()->update(['status' => 'confirmed', 'confirmed_by_user_id' => auth()->id(), 'confirmed_at' => now()->subHour()]), 'bank_matches_void_final');
});
