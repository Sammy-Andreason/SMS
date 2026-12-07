<?php

declare(strict_types=1);

use App\Modules\Banking\Calculation\Candidate;
use App\Modules\Banking\Calculation\Matcher;
use App\Modules\Banking\Calculation\MatchProposal;
use App\Modules\Banking\Calculation\StatementLineView;
use App\Modules\Ledger\Contracts\MoneyLine;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/*
 * The matcher (design 3.10, D45; plan F3a): which statement lines meet which journal lines of the bank, worked out
 * with no database. In order: the same reference key and amount, at most the reference window apart, is matched and
 * confirmed; one deposit whose reference several receipts share within that window, and which they add up to, is
 * matched to each of them and confirmed; else the same amount within the date window, where the line has one such
 * candidate and the candidate fits that line alone, is proposed; everything else is left for the accountant. A
 * candidate is used once a run; a pair turned down is never proposed again; a cancelled or opening line is never a
 * candidate.
 */

/** A statement line as the matcher sees it: $direction 'in' (a debit on the bank) or 'out', $ngultrum still to match. */
function matcherLine(string $id, string $date, string $direction, int $ngultrum, ?string $key = null): StatementLineView
{
    return new StatementLineView($id, CarbonImmutable::parse($date), $direction === 'in' ? Side::Debit : Side::Credit, Money::ngultrum($ngultrum), $key);
}

/** A journal line on the bank (a debit is money in), with $ngultrum still uncleared. */
function matcherCandidate(string $id, string $date, Side $side, int $ngultrum, ?string $key = null, bool $cancelled = false, bool $opening = false, ?int $amount = null): Candidate
{
    $line = new MoneyLine($id, 'journal-'.$id, 'JV-'.$id, CarbonImmutable::parse($date), 'fees.payment', 'source-'.$id, 'recorded', $side, Money::ngultrum($amount ?? $ngultrum), 'Fees received', $cancelled, $opening, 'bank');

    return new Candidate($line, Money::ngultrum($ngultrum), $key);
}

/**
 * The proposals as "line > journal line amount method status", for reading.
 *
 * @param  list<MatchProposal>  $proposals
 * @return list<string>
 */
function matcherRead(array $proposals): array
{
    return array_map(fn (MatchProposal $p): string => "{$p->statementLineId} > {$p->journalLineId} {$p->amount->formatPlain()} {$p->method->value} {$p->status->value}", $proposals);
}

it('a payment with the same bank reference and amount is matched and confirmed', function (): void {
    $lines = [matcherLine('L1', '2026-11-12', 'in', 14_000, 'MB1001')];
    // The receipt keyed MB1001 is matched six weeks back (within the reference window), and before a candidate of the
    // same amount on the day.
    $candidates = [
        matcherCandidate('A', '2026-11-12', Side::Debit, 14_000),
        matcherCandidate('B', '2026-10-01', Side::Debit, 14_000, 'MB1001'),
    ];

    expect(matcherRead(Matcher::propose($lines, $candidates, 3, 90)))->toBe(['L1 > B 14000.00 auto_reference confirmed'])
        // Beside a receipt of the same number and another amount, the one of the same amount is the line's.
        ->and(matcherRead(Matcher::propose($lines, [...$candidates, matcherCandidate('C', '2026-10-01', Side::Debit, 3_000, 'MB1001')], 3, 90)))->toBe(['L1 > B 14000.00 auto_reference confirmed'])
        // Money out meets a credit on the bank the same way.
        ->and(matcherRead(Matcher::propose([matcherLine('L2', '2026-11-15', 'out', 4_500, 'FT1001')], [matcherCandidate('C', '2026-11-15', Side::Credit, 4_500, 'FT1001')], 3, 90)))
        ->toBe(['L2 > C 4500.00 auto_reference confirmed']);
});

it('a reference matches a line and an entry at most the reference window apart, either way', function (): void {
    $line = [matcherLine('L1', '2026-11-12', 'in', 14_000, 'MB1001')];

    // Ninety days before or after the line is within the window; ninety one is not, and too far for the amount alone.
    foreach (['2026-08-14', '2027-02-10'] as $day) {
        expect(matcherRead(Matcher::propose($line, [matcherCandidate('A', $day, Side::Debit, 14_000, 'MB1001')], 3, 90)))->toBe(['L1 > A 14000.00 auto_reference confirmed']);
    }
    foreach (['2026-08-13', '2027-02-11'] as $day) {
        expect(Matcher::propose($line, [matcherCandidate('A', $day, Side::Debit, 14_000, 'MB1001')], 3, 90))->toBe([]);
    }
    // A receipt of the deposit's key out of the window is not one of its receipts: the two near ones add up alone.
    expect(matcherRead(Matcher::propose([matcherLine('L1', '2026-11-20', 'in', 30_000, 'CHQ55')], [
        matcherCandidate('A', '2026-11-18', Side::Debit, 10_000, 'CHQ55'),
        matcherCandidate('B', '2026-11-19', Side::Debit, 20_000, 'CHQ55'),
        matcherCandidate('C', '2026-05-01', Side::Debit, 5_000, 'CHQ55'),
    ], 3, 90)))->toBe(['L1 > A 10000.00 auto_reference confirmed', 'L1 > B 20000.00 auto_reference confirmed'])
        // A reference window of none holds a reference to the line's own day; a day off is then only proposed by amount.
        ->and(matcherRead(Matcher::propose($line, [matcherCandidate('A', '2026-11-11', Side::Debit, 14_000, 'MB1001')], 3, 0)))->toBe(['L1 > A 14000.00 auto_amount proposed']);
});

it('same amount within three days is proposed', function (): void {
    $receipt = [matcherCandidate('A', '2026-11-12', Side::Debit, 5_000)];

    foreach (['2026-11-09', '2026-11-12', '2026-11-15'] as $day) {
        expect(matcherRead(Matcher::propose([matcherLine('L1', $day, 'in', 5_000)], $receipt, 3, 90)))->toBe(['L1 > A 5000.00 auto_amount proposed']);
    }
    // A fourth day either side is outside the window; so is the next day with a window of none.
    foreach (['2026-11-08', '2026-11-16'] as $day) {
        expect(Matcher::propose([matcherLine('L1', $day, 'in', 5_000)], $receipt, 3, 90))->toBe([]);
    }
    expect(matcherRead(Matcher::propose([matcherLine('L1', '2026-11-12', 'in', 5_000)], $receipt, 0, 90)))->toBe(['L1 > A 5000.00 auto_amount proposed'])
        ->and(Matcher::propose([matcherLine('L1', '2026-11-13', 'in', 5_000)], $receipt, 0, 90))->toBe([])
        // A different amount, or a line going the other way, is not proposed.
        ->and(Matcher::propose([matcherLine('L1', '2026-11-12', 'in', 5_001)], $receipt, 3, 90))->toBe([])
        ->and(Matcher::propose([matcherLine('L1', '2026-11-12', 'out', 5_000)], $receipt, 3, 90))->toBe([]);
});

it('same amount within three days with two candidates is left for the accountant', function (): void {
    $candidates = [matcherCandidate('A', '2026-11-11', Side::Debit, 5_000), matcherCandidate('B', '2026-11-13', Side::Debit, 5_000)];

    expect(Matcher::propose([matcherLine('L1', '2026-11-12', 'in', 5_000)], $candidates, 3, 90))->toBe([])
        // And a candidate that would fit two lines is left too.
        ->and(Matcher::propose([matcherLine('L1', '2026-11-12', 'in', 5_000), matcherLine('L2', '2026-11-13', 'in', 5_000)], [matcherCandidate('A', '2026-11-12', Side::Debit, 5_000)], 3, 90))->toBe([])
        // A second candidate going the other way, or of another amount, or outside the window, does not count.
        ->and(matcherRead(Matcher::propose([matcherLine('L1', '2026-11-12', 'in', 5_000)], [
            matcherCandidate('A', '2026-11-12', Side::Debit, 5_000),
            matcherCandidate('B', '2026-11-12', Side::Credit, 5_000),
            matcherCandidate('C', '2026-11-12', Side::Debit, 5_001),
            matcherCandidate('D', '2026-11-20', Side::Debit, 5_000),
        ], 3, 90)))->toBe(['L1 > A 5000.00 auto_amount proposed'])
        // Nor does a second line going the other way, of another amount, or outside the candidate's window.
        ->and(matcherRead(Matcher::propose([
            matcherLine('L1', '2026-11-12', 'in', 5_000),
            matcherLine('L2', '2026-11-12', 'out', 5_000),
            matcherLine('L3', '2026-11-12', 'in', 4_999),
            matcherLine('L4', '2026-11-20', 'in', 5_000),
        ], [matcherCandidate('A', '2026-11-12', Side::Debit, 5_000)], 3, 90)))->toBe(['L1 > A 5000.00 auto_amount proposed']);
});

it('one deposit matches several receipts', function (): void {
    $line = [matcherLine('L1', '2026-11-20', 'in', 30_000, 'CHQ55')];
    $receipts = [
        matcherCandidate('A', '2026-11-18', Side::Debit, 10_000, 'CHQ55'),
        matcherCandidate('B', '2026-11-19', Side::Debit, 12_000, 'CHQ55'),
        matcherCandidate('C', '2026-11-19', Side::Debit, 8_000, 'CHQ55'),
        // Another key, the other side, nothing left to clear: none of them is one of the deposit's receipts.
        matcherCandidate('D', '2026-11-19', Side::Debit, 1_000, 'CHQ56'),
        matcherCandidate('E', '2026-11-19', Side::Credit, 1_000, 'CHQ55'),
        matcherCandidate('F', '2026-11-19', Side::Debit, 0, 'CHQ55', amount: 2_000),
    ];

    expect(matcherRead(Matcher::propose($line, $receipts, 3, 90)))->toBe([
        'L1 > A 10000.00 auto_reference confirmed',
        'L1 > B 12000.00 auto_reference confirmed',
        'L1 > C 8000.00 auto_reference confirmed',
    ])
        // Receipts that do not add up to the deposit are left.
        ->and(Matcher::propose($line, [...$receipts, matcherCandidate('G', '2026-11-19', Side::Debit, 500, 'CHQ55')], 3, 90))->toBe([])
        ->and(Matcher::propose($line, [$receipts[0], $receipts[1]], 3, 90))->toBe([]);
});

it('same number but a different amount is not matched', function (): void {
    expect(Matcher::propose([matcherLine('L1', '2026-11-12', 'in', 14_000, 'MB1001')], [matcherCandidate('A', '2026-11-12', Side::Debit, 13_000, 'MB1001')], 3, 90))->toBe([])
        // Two receipts of the same number and amount: which is it? Left for the accountant.
        ->and(Matcher::propose([matcherLine('L1', '2026-11-12', 'in', 14_000, 'MB1001')], [
            matcherCandidate('A', '2026-10-01', Side::Debit, 14_000, 'MB1001'),
            matcherCandidate('B', '2026-10-02', Side::Debit, 14_000, 'MB1001'),
        ], 3, 90))->toBe([])
        // No key is not a key: a line and a receipt with none are not matched by reference.
        ->and(Matcher::propose([matcherLine('L1', '2026-11-12', 'in', 14_000)], [matcherCandidate('A', '2026-10-01', Side::Debit, 14_000)], 3, 90))->toBe([])
        // The same number on a receipt going the other way is not the line's.
        ->and(Matcher::propose([matcherLine('L1', '2026-11-12', 'in', 14_000, 'MB1001')], [matcherCandidate('A', '2026-10-01', Side::Credit, 14_000, 'MB1001')], 3, 90))->toBe([]);
});

it('a cancelled line is never a candidate', function (): void {
    $line = [matcherLine('L1', '2026-11-12', 'in', 14_000, 'MB1001')];

    expect(Matcher::propose($line, [matcherCandidate('A', '2026-11-12', Side::Debit, 14_000, 'MB1001', cancelled: true)], 3, 90))->toBe([])
        ->and(Matcher::propose([matcherLine('L1', '2026-11-12', 'in', 14_000)], [matcherCandidate('A', '2026-11-12', Side::Debit, 14_000, cancelled: true)], 3, 90))->toBe([])
        // Nor is a line of the opening journal, which no statement shows (L4 carry): it counts as cleared.
        ->and(Matcher::propose($line, [matcherCandidate('A', '2026-11-12', Side::Debit, 14_000, 'MB1001', opening: true)], 3, 90))->toBe([])
        ->and(Matcher::propose([matcherLine('L1', '2026-11-12', 'in', 14_000)], [matcherCandidate('A', '2026-11-12', Side::Debit, 14_000, opening: true)], 3, 90))->toBe([])
        // Beside a cancelled one, the receipt that stands is the one candidate.
        ->and(matcherRead(Matcher::propose([matcherLine('L1', '2026-11-12', 'in', 14_000)], [
            matcherCandidate('A', '2026-11-12', Side::Debit, 14_000, cancelled: true),
            matcherCandidate('B', '2026-11-12', Side::Debit, 14_000, opening: true),
            matcherCandidate('C', '2026-11-12', Side::Debit, 14_000),
        ], 3, 90)))->toBe(['L1 > C 14000.00 auto_amount proposed']);
});

it('leaves for the accountant a reference two open lines share', function (): void {
    // Cheque numbers repeat across banks: two deposits keyed K1 going one way, one receipt. Which is it? Neither is
    // confirmed by its key (review minor 5).
    expect(Matcher::propose([
        matcherLine('L2', '2026-11-13', 'in', 1_000, 'K1'),
        matcherLine('L1', '2026-11-14', 'in', 2_000, 'K1'),
    ], [matcherCandidate('A', '2026-11-01', Side::Debit, 1_000, 'K1')], 3, 90))->toBe([])
        // A line of that key going the other way does not count.
        ->and(matcherRead(Matcher::propose([
            matcherLine('L2', '2026-11-13', 'in', 1_000, 'K1'),
            matcherLine('L1', '2026-11-14', 'out', 1_000, 'K1'),
        ], [matcherCandidate('A', '2026-11-01', Side::Debit, 1_000, 'K1')], 3, 90)))->toBe(['L2 > A 1000.00 auto_reference confirmed']);
});

it('uses a candidate once a run, the earliest line first, and by reference before by amount', function (): void {
    // Two lines of one amount, two receipts of one key each: the earlier line takes them first (then by id on one day).
    expect(matcherRead(Matcher::propose([
        matcherLine('L2', '2026-11-13', 'in', 1_000, 'K1'),
        matcherLine('L1', '2026-11-14', 'in', 1_000, 'K2'),
    ], [matcherCandidate('A', '2026-11-01', Side::Debit, 1_000, 'K2'), matcherCandidate('B', '2026-11-01', Side::Debit, 1_000, 'K1')], 3, 90)))
        ->toBe(['L2 > B 1000.00 auto_reference confirmed', 'L1 > A 1000.00 auto_reference confirmed'])
        ->and(matcherRead(Matcher::propose([
            matcherLine('L2', '2026-11-13', 'in', 1_000, 'K1'),
            matcherLine('L1', '2026-11-13', 'in', 1_000, 'K2'),
        ], [matcherCandidate('A', '2026-11-01', Side::Debit, 1_000, 'K2'), matcherCandidate('B', '2026-11-01', Side::Debit, 1_000, 'K1')], 3, 90)))
        ->toBe(['L1 > A 1000.00 auto_reference confirmed', 'L2 > B 1000.00 auto_reference confirmed']);

    // A, matched by its key, is no longer free for L2 by amount; B alone is, and fits L2 alone (L1 is taken).
    expect(matcherRead(Matcher::propose([
        matcherLine('L1', '2026-11-12', 'in', 1_000, 'K1'),
        matcherLine('L2', '2026-11-12', 'in', 1_000),
    ], [matcherCandidate('A', '2026-11-12', Side::Debit, 1_000, 'K1'), matcherCandidate('B', '2026-11-12', Side::Debit, 1_000)], 3, 90)))->toBe([
        'L1 > A 1000.00 auto_reference confirmed',
        'L2 > B 1000.00 auto_amount proposed',
    ]);

    // A line left for the accountant does not stop a later line being proposed.
    expect(matcherRead(Matcher::propose([
        matcherLine('L1', '2026-11-10', 'in', 2_000),
        matcherLine('L2', '2026-11-12', 'in', 1_000),
    ], [matcherCandidate('A', '2026-11-10', Side::Debit, 2_000), matcherCandidate('B', '2026-11-10', Side::Debit, 2_000), matcherCandidate('C', '2026-11-12', Side::Debit, 1_000)], 3, 90)))
        ->toBe(['L2 > C 1000.00 auto_amount proposed']);

    // A line whose key meets nothing is still proposed by its amount.
    expect(matcherRead(Matcher::propose([matcherLine('L1', '2026-11-12', 'in', 1_000, 'K9')], [matcherCandidate('A', '2026-11-12', Side::Debit, 1_000, 'K1')], 3, 90)))
        ->toBe(['L1 > A 1000.00 auto_amount proposed']);
});

it('matches what is left of a line and of a journal line, not their whole amounts', function (): void {
    // Nu. 4,000 of a Nu. 10,000 deposit is still to match; the receipt has Nu. 4,000 of Nu. 9,000 uncleared.
    expect(matcherRead(Matcher::propose([matcherLine('L1', '2026-11-12', 'in', 4_000, 'K1')], [matcherCandidate('A', '2026-11-12', Side::Debit, 4_000, 'K1', amount: 9_000)], 3, 90)))
        ->toBe(['L1 > A 4000.00 auto_reference confirmed'])
        ->and(matcherRead(Matcher::propose([matcherLine('L1', '2026-11-12', 'in', 4_000)], [matcherCandidate('A', '2026-11-12', Side::Debit, 4_000, amount: 9_000)], 3, 90)))
        ->toBe(['L1 > A 4000.00 auto_amount proposed']);
});

it('a pair already standing in part is not proposed again', function (): void {
    // Nu. 600 of each was matched by hand; Nu. 400 of each is left, the same amount on the same day.
    expect(Matcher::propose([matcherLine('L1', '2026-11-12', 'in', 400)], [matcherCandidate('A', '2026-11-12', Side::Debit, 400, amount: 1_000)], 3, 90, [['L1', 'A']]))->toBe([])
        ->and(Matcher::propose([matcherLine('L1', '2026-11-12', 'in', 400, 'K1')], [matcherCandidate('A', '2026-11-01', Side::Debit, 400, 'K1', amount: 1_000)], 3, 90, [['L1', 'A']]))->toBe([]);
});

it('a proposal the accountant turned down is not proposed again', function (): void {
    $line = [matcherLine('L1', '2026-11-12', 'in', 5_000)];
    $candidates = [matcherCandidate('A', '2026-11-12', Side::Debit, 5_000), matcherCandidate('B', '2026-11-13', Side::Debit, 5_000)];

    expect(Matcher::propose($line, [$candidates[0]], 3, 90, [['L1', 'A']]))->toBe([])
        // With A turned down for L1, B is the one candidate left.
        ->and(matcherRead(Matcher::propose($line, $candidates, 3, 90, [['L1', 'A']])))->toBe(['L1 > B 5000.00 auto_amount proposed'])
        // A pair turned down for another line, or another journal line, does not count.
        ->and(matcherRead(Matcher::propose($line, [$candidates[0]], 3, 90, [['L2', 'A'], ['L1', 'B']])))->toBe(['L1 > A 5000.00 auto_amount proposed'])
        // A turned down for L2 fits L1 alone.
        ->and(matcherRead(Matcher::propose([...$line, matcherLine('L2', '2026-11-12', 'in', 5_000)], [$candidates[0]], 3, 90, [['L2', 'A']])))->toBe(['L1 > A 5000.00 auto_amount proposed'])
        // A match by reference the accountant undid is not made again either.
        ->and(Matcher::propose([matcherLine('L1', '2026-11-12', 'in', 5_000, 'K1')], [matcherCandidate('A', '2026-11-01', Side::Debit, 5_000, 'K1')], 3, 90, [['L1', 'A']]))->toBe([])
        ->and(Matcher::propose([matcherLine('L1', '2026-11-12', 'in', 5_000, 'K1')], [matcherCandidate('A', '2026-11-01', Side::Debit, 2_000, 'K1'), matcherCandidate('B', '2026-11-01', Side::Debit, 3_000, 'K1')], 3, 90, [['L1', 'B']]))->toBe([]);
});

it('proposes nothing from nothing', function (): void {
    expect(Matcher::propose([], [matcherCandidate('A', '2026-11-12', Side::Debit, 5_000)], 3, 90))->toBe([])
        ->and(Matcher::propose([matcherLine('L1', '2026-11-12', 'in', 5_000)], [], 3, 90))->toBe([]);
});
