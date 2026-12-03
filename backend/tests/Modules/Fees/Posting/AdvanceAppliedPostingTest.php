<?php

declare(strict_types=1);

use App\Modules\Fees\Posting\AdvanceApplied;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// P8, the accountant's worked example (design 4.4): advance a student already paid, used later for a charge, moves
// from Fees received in advance to Fees receivable for that student. No money moves and nothing is income.

it('P8: applying Nu. 6,000 of advance debits advance and credits receivable', function (): void {
    $request = AdvanceApplied::request('allocation-1', 'pema', Money::ngultrum(6_000), CarbonImmutable::parse('2027-04-01'), 'Advance applied: Tuition, April 2027');

    // Debit  Fees received in advance (Pema)          Nu. 6,000.00
    // Credit Fees receivable (Pema)                   Nu. 6,000.00
    $student = PartyKind::Student->value;
    expect(array_map(fn (PostingLine $line): array => [
        $line->account->isMapping ? "mapping {$line->account->value}" : "account {$line->account->value}",
        $line->side->name,
        $line->amount->format(),
        $line->party === null ? null : "{$line->party->kind->value} {$line->party->id}",
    ], $request->lines))->toBe([
        ['mapping fees.advance', 'Debit', 'Nu. 6,000.00', "{$student} pema"],
        ['mapping fees.receivable', 'Credit', 'Nu. 6,000.00', "{$student} pema"],
    ])
        // Dated the day it is applied, keyed by the allocation, an ordinary posting.
        ->and($request->entryDate->toDateString())->toBe('2027-04-01')
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe(['fees.allocation', 'allocation-1', 'applied'])
        ->and([AdvanceApplied::SOURCE_TYPE, AdvanceApplied::EVENT])->toBe(['fees.allocation', 'applied'])
        ->and($request->kind)->toBe(PostingKind::Normal)
        ->and($request->description)->toBe('Advance applied: Tuition, April 2027');
});
