<?php

declare(strict_types=1);

use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// P24, the accountant's worked example (pilot plan B2.2a; the pilot spec's P18): a family pays the school a refundable
// security deposit. The bank takes the money in one line, the line its statement shows; the school owes it back, so
// Security deposits held is credited for the student. It is never income, and never fees owed or paid in advance.

it('P24: a deposit of Nu. 12,500 received by transfer debits the bank and credits Security deposits held for the student', function (): void {
    $request = DepositReceived::request('deposit-1', 'pema', 'bank-1100', Money::ngultrum(12_500), CarbonImmutable::parse('2026-03-12'), 'Security deposit DEP-2026-000001');

    // Debit  Bank of Bhutan (1100)                         Nu. 12,500.00
    // Credit Security deposits held (Pema)                 Nu. 12,500.00
    expect(array_map(fn (PostingLine $line): array => [
        $line->account->isMapping ? "mapping {$line->account->value}" : "account {$line->account->value}",
        $line->side->name,
        $line->amount->format(),
        $line->party === null ? null : "{$line->party->kind->value} {$line->party->id}",
    ], $request->lines))->toBe([
        ['account bank-1100', 'Debit', 'Nu. 12,500.00', null],
        ['mapping fees.deposit', 'Credit', 'Nu. 12,500.00', 'student pema'],
    ])
        // Dated the deposit's entry date, keyed by the deposit, an ordinary posting.
        ->and($request->entryDate->toDateString())->toBe('2026-03-12')
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe(['fees.deposit', 'deposit-1', 'recorded'])
        ->and([DepositReceived::SOURCE_TYPE, DepositReceived::EVENT, DepositReceived::HELD])->toBe(['fees.deposit', 'recorded', 'fees.deposit'])
        ->and($request->kind)->toBe(PostingKind::Normal)
        ->and($request->description)->toBe('Security deposit DEP-2026-000001');
});
