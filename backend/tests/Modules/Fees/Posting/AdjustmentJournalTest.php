<?php

declare(strict_types=1);

use App\Modules\Fees\Posting\AdjustmentJournal;
use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// The shape every adjustment of a charge posts in (design 4.4, P3, P4, P5), the accountant's worked example: the
// account the recipe names is debited what the student no longer owes, and Fees receivable credited it for the
// student. Keyed by the adjustment, so it is posted once and its reversal found by the key.

it('an adjustment debits the account named and credits receivable for the student', function (): void {
    $request = AdjustmentJournal::request(AccountRef::id('concessions-4110'), 'adjustment-1', 'student-1', Money::ngultrum(1_400), CarbonImmutable::parse('2027-03-01'), 'Concession: Tuition, March 2027');

    // Debit  The account named (here a concession account)   Nu. 1,400.00
    // Credit Fees receivable (Pema, the student)              Nu. 1,400.00
    expect(array_map(fn (PostingLine $line): array => [
        $line->account->isMapping ? "mapping {$line->account->value}" : "account {$line->account->value}",
        $line->side->name,
        $line->amount->format(),
        $line->party === null ? null : "{$line->party->kind->value} {$line->party->id}",
    ], $request->lines))->toBe([
        ['account concessions-4110', 'Debit', 'Nu. 1,400.00', null],
        ['mapping fees.receivable', 'Credit', 'Nu. 1,400.00', PartyKind::Student->value.' student-1'],
    ])
        ->and($request->entryDate->toDateString())->toBe('2027-03-01')
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe(['fees.adjustment', 'adjustment-1', 'applied'])
        ->and($request->kind)->toBe(PostingKind::Normal)
        ->and($request->description)->toBe('Concession: Tuition, March 2027');
});
