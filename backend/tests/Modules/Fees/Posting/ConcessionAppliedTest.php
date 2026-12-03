<?php

declare(strict_types=1);

use App\Modules\Fees\Calculation\ExpectedCharge;
use App\Modules\Fees\Calculation\Input\FeeConcessionFacts;
use App\Modules\Fees\ConcessionMethod;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Posting\ConcessionApplied;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Platform\Money\Money;
use App\Platform\Money\RoundingMode;
use Carbon\CarbonImmutable;

// P3, the accountant's worked example (design 4.4): a concession written with a new charge takes its part off what
// the student owes and puts it into the head's concession account (a contra income), on the day the charge is issued.
// The charge keeps its gross Nu. 14,000 (P1); income, concessions and net all show in the books.

it('P3: a 25% scholarship on Nu. 14,000 debits concessions 3,500 and credits receivable', function (): void {
    $march = CarbonImmutable::parse('2027-03-01');
    $charge = (new ExpectedCharge('tuition', FeeBasis::Plan, $march, $march->endOfMonth()->startOfDay(), 1, 'row', 'line', Money::ngultrum(14_000), Money::ngultrum(14_000), $march, $march->addDays(9)))
        ->withConcessions([new FeeConcessionFacts('scholarship', 'tuition', ConcessionMethod::Percent, '0.250000', null, $march, null)], RoundingMode::HalfUpNgultrum);
    $amount = $charge->concessions[0]->amount ?? Money::zero();

    $request = ConcessionApplied::request('adjustment-1', 'student-1', 'concessions-4900', $amount, $charge->issuedOn, 'Scholarship, Tuition, March 2027');

    // Debit  Fee concessions                        Nu. 3,500.00
    // Credit Fees receivable (Pema, the student)    Nu. 3,500.00
    expect(array_map(fn (PostingLine $line): array => [
        $line->account->isMapping ? "mapping {$line->account->value}" : "account {$line->account->value}",
        $line->side->name,
        $line->amount->format(),
        $line->party === null ? null : "{$line->party->kind->value} {$line->party->id}",
    ], $request->lines))->toBe([
        ['account concessions-4900', 'Debit', 'Nu. 3,500.00', null],
        ['mapping fees.receivable', 'Credit', 'Nu. 3,500.00', PartyKind::Student->value.' student-1'],
    ])
        // Dated the day the charge is issued, keyed by the adjustment, an ordinary posting.
        ->and($request->entryDate->toDateString())->toBe('2027-03-01')
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe(['fees.adjustment', 'adjustment-1', 'applied'])
        ->and($request->kind)->toBe(PostingKind::Normal)
        ->and($request->description)->toBe('Scholarship, Tuition, March 2027');
});
