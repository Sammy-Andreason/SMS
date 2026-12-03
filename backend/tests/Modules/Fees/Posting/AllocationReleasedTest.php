<?php

declare(strict_types=1);

use App\Modules\Fees\Posting\AllocationReleased;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// P9, the accountant's worked example (design 4.4): money a standing payment had put on a charge is released back to
// the student's advance (a paid charge cancelled, C10a). The receivable comes back and the advance grows by as much;
// no money moves and nothing is income. A payment's void releases its allocations with no P9 of their own.

it('P9: releasing Nu. 14,000 debits receivable and credits advance', function (): void {
    $request = AllocationReleased::request('release-1', 'pema', Money::ngultrum(14_000), CarbonImmutable::parse('2026-11-16'), 'Released to advance: Tuition, March 2026');

    // Debit  Fees receivable (Pema)                   Nu. 14,000.00
    // Credit Fees received in advance (Pema)          Nu. 14,000.00
    expect(array_map(fn (PostingLine $line): array => [
        $line->account->isMapping ? "mapping {$line->account->value}" : "account {$line->account->value}",
        $line->side->name,
        $line->amount->format(),
        $line->party === null ? null : "{$line->party->kind->value} {$line->party->id}",
    ], $request->lines))->toBe([
        ['mapping fees.receivable', 'Debit', 'Nu. 14,000.00', 'student pema'],
        ['mapping fees.advance', 'Credit', 'Nu. 14,000.00', 'student pema'],
    ])
        // Dated the day it is released, keyed by the releasing row, an ordinary posting.
        ->and($request->entryDate->toDateString())->toBe('2026-11-16')
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe(['fees.allocation', 'release-1', 'released'])
        ->and([AllocationReleased::SOURCE_TYPE, AllocationReleased::EVENT])->toBe(['fees.allocation', 'released'])
        ->and($request->kind)->toBe(PostingKind::Normal)
        ->and($request->description)->toBe('Released to advance: Tuition, March 2026');
});
