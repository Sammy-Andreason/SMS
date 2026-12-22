<?php

declare(strict_types=1);

use App\Modules\Fees\Posting\DepositKept;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// P21, the accountant's worked example (pilot plan B2.4b): the principal approves keeping part of a leaver's security
// deposit for damages. The school no longer owes that part back, so Security deposits held is debited for the student,
// and the part becomes income of its own, Deposits kept for damages (4295, R46). No money moves.

it('P21: Nu. 2,500 kept for damages debits Security deposits held for the student and credits Deposits kept for damages', function (): void {
    $request = DepositKept::request('release-1', 'pema', Money::ngultrum(2_500), CarbonImmutable::parse('2026-11-15'), 'Security deposit kept for damages');

    // Debit  Security deposits held (Pema)                 Nu. 2,500.00
    // Credit Deposits kept for damages                     Nu. 2,500.00
    expect(array_map(fn (PostingLine $line): array => [
        $line->account->isMapping ? "mapping {$line->account->value}" : "account {$line->account->value}",
        $line->side->name,
        $line->amount->format(),
        $line->party === null ? null : "{$line->party->kind->value} {$line->party->id}",
    ], $request->lines))->toBe([
        ['mapping fees.deposit', 'Debit', 'Nu. 2,500.00', 'student pema'],
        ['mapping fees.deposit_kept', 'Credit', 'Nu. 2,500.00', null],
    ])
        // Dated the approval day, keyed by the release under `kept` (its refund posts under `paid`, P20).
        ->and($request->entryDate->toDateString())->toBe('2026-11-15')
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe(['fees.deposit_release', 'release-1', 'kept'])
        ->and([DepositKept::SOURCE_TYPE, DepositKept::EVENT, DepositKept::INCOME])->toBe(['fees.deposit_release', 'kept', 'fees.deposit_kept'])
        ->and($request->kind)->toBe(PostingKind::Normal)
        ->and($request->description)->toBe('Security deposit kept for damages');
});
