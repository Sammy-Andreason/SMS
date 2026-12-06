<?php

declare(strict_types=1);

use App\Modules\Banking\AdjustmentDirection;
use App\Modules\Banking\Posting\BankAdjustmentRecorded;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// P16 and P17, the accountant's worked examples (design 4.4): what the bank did on its own. A charge it took is an
// expense (debit Bank charges) and less in the bank (credit the bank); interest it paid is more in the bank (debit the
// bank) and income (credit Bank interest earned).

/** @return list<array{bool, string, string, string, mixed}> */
function adjustmentLines(PostingRequest $request): array
{
    return array_map(fn (PostingLine $line): array => [$line->account->isMapping, $line->account->value, $line->side->name, $line->amount->format(), $line->party], $request->lines);
}

it('P16: a bank charge of Nu. 150 debits bank charges and credits the bank', function (): void {
    $request = BankAdjustmentRecorded::request('adjustment-1', 'bank-1100', AdjustmentDirection::MoneyOut, 'charges-5460', Money::ngultrum(150), CarbonImmutable::parse('2026-11-30'), 'Service charge');

    // Debit  Bank charges                Nu. 150.00
    // Credit Bank account                Nu. 150.00
    expect(adjustmentLines($request))->toBe([
        [false, 'charges-5460', 'Debit', 'Nu. 150.00', null],
        [false, 'bank-1100', 'Credit', 'Nu. 150.00', null],
    ])
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe(['banking.adjustment', 'adjustment-1', 'recorded'])
        ->and($request->entryDate->toDateString())->toBe('2026-11-30')
        ->and($request->kind)->toBe(PostingKind::Normal);
});

it('P17: interest of Nu. 1,200 debits the bank and credits bank interest', function (): void {
    $request = BankAdjustmentRecorded::request('adjustment-2', 'bank-1100', AdjustmentDirection::MoneyIn, 'interest-4210', Money::ngultrum(1_200), CarbonImmutable::parse('2026-11-30'), 'Interest');

    // Debit  Bank account                Nu. 1,200.00
    // Credit Bank interest earned        Nu. 1,200.00
    expect(adjustmentLines($request))->toBe([
        [false, 'bank-1100', 'Debit', 'Nu. 1,200.00', null],
        [false, 'interest-4210', 'Credit', 'Nu. 1,200.00', null],
    ])
        ->and([BankAdjustmentRecorded::SOURCE_TYPE, BankAdjustmentRecorded::EVENT])->toBe(['banking.adjustment', 'recorded']);
});
