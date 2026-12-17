<?php

declare(strict_types=1);

use App\Modules\Fees\Posting\PlanDiscountGiven;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// P23 (pilot plan F2.2; spec 6.1, R33): the discount earned by paying the year's tuition in time is taken off what the
// student owes and put into the head's concession account, as a concession is (P3), through the journal P3 to P5 share.

it('P23: a plan discount of Nu. 7,500 debits Fee concessions and scholarships and credits Fees receivable for the student', function (): void {
    $request = PlanDiscountGiven::request('adjustment-1', 'student-1', 'concessions-4900', Money::ngultrum(7_500), CarbonImmutable::parse('2027-03-31'), 'Discount for paying in time: Tuition, March 2027 to February 2028');

    // Debit  Fee concessions and scholarships       Nu. 7,500.00
    // Credit Fees receivable (the student)          Nu. 7,500.00
    expect(array_map(fn (PostingLine $line): array => [
        $line->account->isMapping ? "mapping {$line->account->value}" : "account {$line->account->value}",
        $line->side->name,
        $line->amount->format(),
        $line->party === null ? null : "{$line->party->kind->value} {$line->party->id}",
    ], $request->lines))->toBe([
        ['account concessions-4900', 'Debit', 'Nu. 7,500.00', null],
        ['mapping fees.receivable', 'Credit', 'Nu. 7,500.00', PartyKind::Student->value.' student-1'],
    ])
        // Dated the entry date of the money that earned it, keyed by the adjustment, an ordinary posting.
        ->and($request->entryDate->toDateString())->toBe('2027-03-31')
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe(['fees.adjustment', 'adjustment-1', 'applied'])
        ->and($request->kind)->toBe(PostingKind::Normal)
        ->and($request->description)->toBe('Discount for paying in time: Tuition, March 2027 to February 2028');
});
