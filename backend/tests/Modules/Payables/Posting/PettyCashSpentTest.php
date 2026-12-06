<?php

declare(strict_types=1);

use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Payables\Posting\PettyCashSpent;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// P14, the accountant's worked example (design 4.4; D41): Nu. 850 of stationery bought from the petty cash float. The
// expense is debited with what was spent, the float credited: the box holds that much less.

it('P14: Nu. 850 of stationery from petty cash debits stationery and credits petty cash', function (): void {
    $request = PettyCashSpent::request('voucher-1', 'stationery-5120', 'petty-1020', Money::ngultrum(850), CarbonImmutable::parse('2026-11-14'), 'Petty cash PC-2026-000001: Printer paper');

    // Debit  Stationery and printing     Nu. 850.00
    // Credit Petty cash                  Nu. 850.00
    expect(array_map(fn (PostingLine $line): array => [$line->account->isMapping, $line->account->value, $line->side->name, $line->amount->format(), $line->party], $request->lines))->toBe([
        [false, 'stationery-5120', 'Debit', 'Nu. 850.00', null],
        [false, 'petty-1020', 'Credit', 'Nu. 850.00', null],
    ])
        ->and($request->entryDate->toDateString())->toBe('2026-11-14')
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe(['payables.petty_cash_voucher', 'voucher-1', 'recorded'])
        ->and([PettyCashSpent::SOURCE_TYPE, PettyCashSpent::EVENT])->toBe(['payables.petty_cash_voucher', 'recorded'])
        ->and($request->kind)->toBe(PostingKind::Normal)
        ->and($request->description)->toBe('Petty cash PC-2026-000001: Printer paper');
});
