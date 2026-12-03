<?php

declare(strict_types=1);

use App\Modules\Fees\Calculation\AllocationResult;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// P6, the accountant's worked example (design 4.4): a payment debits the account it was paid into for the whole
// amount, in one line, and credits each student's receivable for what settled their charges and their advance for
// the rest. The money is never income by itself.

/** @return list<array{string, string, string, string|null}> */
function prLines(PostingRequest $request): array
{
    return array_map(fn (PostingLine $line): array => [
        $line->account->isMapping ? "mapping {$line->account->value}" : "account {$line->account->value}",
        $line->side->name,
        $line->amount->format(),
        $line->party === null ? null : "{$line->party->kind->value} {$line->party->id}",
    ], $request->lines);
}

/**
 * A student's part: allocations of $ngultrum each (to made-up charges), and $advance held.
 *
 * @param  list<int>  $ngultrum
 */
function prResult(array $ngultrum, int $advance): AllocationResult
{
    return new AllocationResult(array_map(fn (int $n): array => ['chargeId' => "charge-{$n}", 'amount' => Money::ngultrum($n)], $ngultrum), Money::ngultrum($advance));
}

it('P6: Nu. 20,000 by mBoB for a Nu. 14,000 charge debits the bank 20,000, credits receivable 14,000 and advance 6,000', function (): void {
    $request = PaymentRecorded::request('payment-1', 'bank-1100', Money::ngultrum(20_000), CarbonImmutable::parse('2027-03-12'), 'Receipt RCT-2027-000001', [
        'pema' => prResult([14_000], 6_000),
    ]);

    // Debit  Bank of Bhutan                          Nu. 20,000.00
    // Credit Fees receivable (Pema)                  Nu. 14,000.00
    // Credit Fees received in advance (Pema)         Nu.  6,000.00
    $student = PartyKind::Student->value;
    expect(prLines($request))->toBe([
        ['account bank-1100', 'Debit', 'Nu. 20,000.00', null],
        ['mapping fees.receivable', 'Credit', 'Nu. 14,000.00', "{$student} pema"],
        ['mapping fees.advance', 'Credit', 'Nu. 6,000.00', "{$student} pema"],
    ])
        // Dated the entry date, keyed by the payment, an ordinary posting.
        ->and($request->entryDate->toDateString())->toBe('2027-03-12')
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe(['fees.payment', 'payment-1', 'recorded'])
        ->and($request->kind)->toBe(PostingKind::Normal)
        ->and($request->description)->toBe('Receipt RCT-2027-000001');
});

it('P6 for siblings: one bank line of the whole, and each child\'s credits for that child; nothing credited of nothing', function (): void {
    // Nu. 30,000 for three children: Pema's Nu. 14,000 settles two charges (one credit of their sum); Karma has nothing due, so it is all advance;
    // Dawa's Nu. 2,000 settles part of a charge, with no advance.
    $request = PaymentRecorded::request('payment-2', 'bank-1100', Money::ngultrum(30_000), CarbonImmutable::parse('2027-03-12'), 'Receipt', [
        'pema' => prResult([10_000, 4_000], 0),
        'karma' => prResult([], 14_000),
        'dawa' => prResult([2_000], 0),
    ]);

    $student = PartyKind::Student->value;
    expect(prLines($request))->toBe([
        ['account bank-1100', 'Debit', 'Nu. 30,000.00', null],
        ['mapping fees.receivable', 'Credit', 'Nu. 14,000.00', "{$student} pema"],
        ['mapping fees.advance', 'Credit', 'Nu. 14,000.00', "{$student} karma"],
        ['mapping fees.receivable', 'Credit', 'Nu. 2,000.00', "{$student} dawa"],
    ]);
});
