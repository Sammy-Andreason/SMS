<?php

declare(strict_types=1);

use App\Modules\Banking\Posting\TransferRecorded;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// P15, the accountant's worked example (design 4.4): Nu. 40,000 of the day's cash taken to the bank. The receiving
// account (the bank) is debited, the paying one (cash on hand) credited: the money moved, the school is no richer.

it('P15: banking Nu. 40,000 of cash debits the bank and credits cash on hand', function (): void {
    $request = TransferRecorded::request('transfer-1', 'cash-1010', 'bank-1100', Money::ngultrum(40_000), CarbonImmutable::parse('2026-11-14'), 'Cash banked');

    // Debit  Bank account                Nu. 40,000.00
    // Credit Cash on hand                Nu. 40,000.00
    expect(array_map(fn (PostingLine $line): array => [$line->account->isMapping, $line->account->value, $line->side->name, $line->amount->format(), $line->party], $request->lines))->toBe([
        [false, 'bank-1100', 'Debit', 'Nu. 40,000.00', null],
        [false, 'cash-1010', 'Credit', 'Nu. 40,000.00', null],
    ])
        ->and($request->entryDate->toDateString())->toBe('2026-11-14')
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe(['banking.transfer', 'transfer-1', 'recorded'])
        ->and([TransferRecorded::SOURCE_TYPE, TransferRecorded::EVENT])->toBe(['banking.transfer', 'recorded'])
        ->and($request->kind)->toBe(PostingKind::Normal)
        ->and($request->description)->toBe('Cash banked');
});
