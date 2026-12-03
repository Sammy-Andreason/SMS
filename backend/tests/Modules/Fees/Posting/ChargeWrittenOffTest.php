<?php

declare(strict_types=1);

use App\Modules\Fees\Posting\ChargeWrittenOff;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// P5, the accountant's worked example (design 4.4, D26): a debt the principal agrees will not be paid. The income
// stays (the fee was earned); the loss goes to Bad debts written off, and the student owes that much less.

it('P5: writing off Nu. 14,000 debits bad debts and credits receivable', function (): void {
    $request = ChargeWrittenOff::request('adjustment-1', 'student-1', Money::ngultrum(14_000), CarbonImmutable::parse('2027-03-20'), 'Written off: Tuition, March 2027');

    // Debit  Bad debts written off                  Nu. 14,000.00
    // Credit Fees receivable (Pema, the student)    Nu. 14,000.00
    expect(array_map(fn (PostingLine $line): array => [
        $line->account->isMapping ? "mapping {$line->account->value}" : "account {$line->account->value}",
        $line->side->name,
        $line->amount->format(),
        $line->party === null ? null : "{$line->party->kind->value} {$line->party->id}",
    ], $request->lines))->toBe([
        ['mapping fees.bad_debts', 'Debit', 'Nu. 14,000.00', null],
        ['mapping fees.receivable', 'Credit', 'Nu. 14,000.00', PartyKind::Student->value.' student-1'],
    ])
        ->and($request->entryDate->toDateString())->toBe('2027-03-20')
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe(['fees.adjustment', 'adjustment-1', 'applied'])
        ->and($request->kind)->toBe(PostingKind::Normal)
        ->and($request->description)->toBe('Written off: Tuition, March 2027');
});
