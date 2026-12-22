<?php

declare(strict_types=1);

use App\Modules\Fees\Posting\DepositRefundPaid;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// P20, the accountant's worked example (pilot plan B2.5): the refund part of a released security deposit is paid back
// to the family by transfer. The school no longer owes it, so Security deposits held is debited for the student and
// the bank it was paid from credited. Nothing is income or expense.

it('P20: a deposit refund of Nu. 8,000 paid by transfer debits Security deposits held for the student and credits the bank', function (): void {
    $request = DepositRefundPaid::request('release-1', 'pema', 'bank-account', Money::ngultrum(8_000), CarbonImmutable::parse('2026-11-15'), 'Security deposit refund RF-2026-000001: The student has left');

    // Debit  Security deposits held (Pema)                 Nu. 8,000.00
    // Credit Bank of Bhutan                                Nu. 8,000.00
    expect(array_map(fn (PostingLine $line): array => [
        $line->account->isMapping ? "mapping {$line->account->value}" : "account {$line->account->value}",
        $line->side->name,
        $line->amount->format(),
        $line->party === null ? null : "{$line->party->kind->value} {$line->party->id}",
    ], $request->lines))->toBe([
        ['mapping fees.deposit', 'Debit', 'Nu. 8,000.00', 'student pema'],
        ['account bank-account', 'Credit', 'Nu. 8,000.00', null],
    ])
        // Dated the day it was paid, keyed by the release under `paid` (its damages part is `kept`, P21).
        ->and($request->entryDate->toDateString())->toBe('2026-11-15')
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe(['fees.deposit_release', 'release-1', 'paid'])
        ->and([DepositRefundPaid::SOURCE_TYPE, DepositRefundPaid::EVENT])->toBe(['fees.deposit_release', 'paid'])
        ->and($request->kind)->toBe(PostingKind::Normal)
        ->and($request->description)->toBe('Security deposit refund RF-2026-000001: The student has left');
});
