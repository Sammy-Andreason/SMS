<?php

declare(strict_types=1);

use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// P1, the accountant's worked example (design 4.4): a charge issued puts what the student owes on Fees receivable
// and the fee into the head's income, on the day it is issued (D27).

it('P1: a Nu. 14,000 tuition charge debits receivable for the student and credits tuition fees', function (): void {
    $request = ChargeIssued::request('charge-1', 'student-1', 'tuition-fees-4010', Money::ngultrum(14_000), CarbonImmutable::parse('2027-03-01'), 'Tuition, March 2027');

    // Debit  Fees receivable (Pema, the student)  Nu. 14,000.00
    // Credit Tuition fees                          Nu. 14,000.00
    expect(array_map(fn (PostingLine $line): array => [
        $line->account->isMapping ? "mapping {$line->account->value}" : "account {$line->account->value}",
        $line->side->name,
        $line->amount->format(),
        $line->party === null ? null : "{$line->party->kind->value} {$line->party->id}",
    ], $request->lines))->toBe([
        ['mapping fees.receivable', 'Debit', 'Nu. 14,000.00', PartyKind::Student->value.' student-1'],
        ['account tuition-fees-4010', 'Credit', 'Nu. 14,000.00', null],
    ])
        // Dated the day it is issued, keyed by the charge, an ordinary posting.
        ->and($request->entryDate->toDateString())->toBe('2027-03-01')
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe(['fees.charge', 'charge-1', 'issued'])
        ->and($request->kind)->toBe(PostingKind::Normal)
        ->and($request->description)->toBe('Tuition, March 2027')
        ->and($request->lines[0]->side)->toBe(Side::Debit);
});
