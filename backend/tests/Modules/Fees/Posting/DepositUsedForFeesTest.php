<?php

declare(strict_types=1);

use App\Modules\Fees\Posting\DepositUsedForFees;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// P22, the accountant's worked example (pilot plan B2.4b; plan N5): the principal approves using part of a security
// deposit for the fees the student owes. It becomes a fee payment "From the security deposit", so it is keyed as that
// payment's record; Security deposits held is debited and Fees received in advance credited, both for the student, and
// the advance then pays the oldest fees owed (P8). No money comes into the bank.

it('P22: Nu. 2,000 used for fees debits Security deposits held and credits Fees received in advance, both for the student', function (): void {
    $request = DepositUsedForFees::request('payment-1', 'pema', Money::ngultrum(2_000), CarbonImmutable::parse('2026-11-15'), 'Security deposit used for fees, DEP-2026-000002');

    // Debit  Security deposits held (Pema)                 Nu. 2,000.00
    // Credit Fees received in advance (Pema)               Nu. 2,000.00
    expect(array_map(fn (PostingLine $line): array => [
        $line->account->isMapping ? "mapping {$line->account->value}" : "account {$line->account->value}",
        $line->side->name,
        $line->amount->format(),
        $line->party === null ? null : "{$line->party->kind->value} {$line->party->id}",
    ], $request->lines))->toBe([
        ['mapping fees.deposit', 'Debit', 'Nu. 2,000.00', 'student pema'],
        ['mapping fees.advance', 'Credit', 'Nu. 2,000.00', 'student pema'],
    ])
        // Dated the approval day, keyed as the payment from the deposit's record (as P6 and P7 are keyed).
        ->and($request->entryDate->toDateString())->toBe('2026-11-15')
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe(['fees.payment', 'payment-1', 'recorded'])
        ->and($request->kind)->toBe(PostingKind::Normal)
        ->and($request->description)->toBe('Security deposit used for fees, DEP-2026-000002');
});
