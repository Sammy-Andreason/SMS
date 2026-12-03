<?php

declare(strict_types=1);

use App\Modules\Fees\Posting\ChargeCancelled;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// P4, the accountant's worked example (design 4.4): a cancellation is a credit note in effect. The income the charge
// put into its head's account (P1) comes out again, and the student owes that much less, on the day it is cancelled.
// The charge keeps its gross amount; the cancellation shows beside it.

it('P4: cancelling Nu. 14,000 of tuition debits tuition fees and credits receivable', function (): void {
    $request = ChargeCancelled::request('adjustment-1', 'student-1', 'tuition-4100', Money::ngultrum(14_000), CarbonImmutable::parse('2027-03-20'), 'Cancelled: Tuition, March 2027');

    // Debit  Tuition fees                           Nu. 14,000.00
    // Credit Fees receivable (Pema, the student)    Nu. 14,000.00
    expect(array_map(fn (PostingLine $line): array => [
        $line->account->isMapping ? "mapping {$line->account->value}" : "account {$line->account->value}",
        $line->side->name,
        $line->amount->format(),
        $line->party === null ? null : "{$line->party->kind->value} {$line->party->id}",
    ], $request->lines))->toBe([
        ['account tuition-4100', 'Debit', 'Nu. 14,000.00', null],
        ['mapping fees.receivable', 'Credit', 'Nu. 14,000.00', PartyKind::Student->value.' student-1'],
    ])
        // Dated the day it is cancelled, keyed by the adjustment like P3, an ordinary posting.
        ->and($request->entryDate->toDateString())->toBe('2027-03-20')
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe(['fees.adjustment', 'adjustment-1', 'applied'])
        ->and($request->kind)->toBe(PostingKind::Normal)
        ->and($request->description)->toBe('Cancelled: Tuition, March 2027');
});
