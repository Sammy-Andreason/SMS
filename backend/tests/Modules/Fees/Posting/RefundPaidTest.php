<?php

declare(strict_types=1);

use App\Modules\Fees\Posting\RefundPaid;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// P10, the accountant's worked example (design 4.4, D25): money a family paid beyond what was due, held in advance,
// is paid back to them once the principal has approved the refund. The advance falls by what is paid and so does the
// money account it is paid from; nothing is income or expense. Posted when it is marked paid, never when approved.

it('P10: refunding Nu. 6,000 of advance by transfer debits advance and credits the bank', function (): void {
    $request = RefundPaid::request('refund-1', 'pema', Money::ngultrum(6_000), CarbonImmutable::parse('2026-11-14'), 'bank-1100', 'Refund RF-2026-000001: paid twice');

    // Debit  Fees received in advance (Pema)          Nu. 6,000.00
    // Credit Bank of Bhutan (1100)                    Nu. 6,000.00
    expect(array_map(fn (PostingLine $line): array => [
        $line->account->isMapping ? "mapping {$line->account->value}" : "account {$line->account->value}",
        $line->side->name,
        $line->amount->format(),
        $line->party === null ? null : "{$line->party->kind->value} {$line->party->id}",
    ], $request->lines))->toBe([
        ['mapping fees.advance', 'Debit', 'Nu. 6,000.00', 'student pema'],
        ['account bank-1100', 'Credit', 'Nu. 6,000.00', null],
    ])
        // Dated the day it was paid, keyed by the refund, an ordinary posting.
        ->and($request->entryDate->toDateString())->toBe('2026-11-14')
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe(['fees.refund', 'refund-1', 'paid'])
        ->and([RefundPaid::SOURCE_TYPE, RefundPaid::EVENT])->toBe(['fees.refund', 'paid'])
        ->and($request->kind)->toBe(PostingKind::Normal)
        ->and($request->description)->toBe('Refund RF-2026-000001: paid twice');
});
