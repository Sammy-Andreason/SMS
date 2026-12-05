<?php

declare(strict_types=1);

use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Payables\Posting\BillApproved;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// P11, the accountant's worked example (design 4.4; D37, D38): a supplier's bill is an expense when it is approved,
// at its full amount with no tax line. Each line's account is debited (an expense, or equipment bought), and accounts
// payable credited for the supplier with the whole bill, which the school now owes them. Lines on one account post
// as one.

it('P11: a bill of Nu. 12,500 for stationery 4,500 and repairs 8,000 debits both expenses and credits accounts payable for the supplier', function (): void {
    $request = BillApproved::request('bill-1', 'druk', [
        ['account_id' => 'stationery-5120', 'amount' => Money::ngultrum(3_000)],
        ['account_id' => 'repairs-5230', 'amount' => Money::ngultrum(8_000)],
        ['account_id' => 'stationery-5120', 'amount' => Money::ngultrum(1_500)],
    ], CarbonImmutable::parse('2026-11-10'), 'Bill INV-101 from Druk Stationers: paper and a repair');

    // Debit  Stationery and printing (5120)            Nu. 4,500.00
    // Debit  Repairs and maintenance (5230)            Nu. 8,000.00
    // Credit Accounts payable (Druk Stationers)        Nu. 12,500.00
    expect(array_map(fn (PostingLine $line): array => [
        $line->account->isMapping ? "mapping {$line->account->value}" : "account {$line->account->value}",
        $line->side->name,
        $line->amount->format(),
        $line->party === null ? null : "{$line->party->kind->value} {$line->party->id}",
    ], $request->lines))->toBe([
        ['account stationery-5120', 'Debit', 'Nu. 4,500.00', null],
        ['account repairs-5230', 'Debit', 'Nu. 8,000.00', null],
        ['mapping payables.payable', 'Credit', 'Nu. 12,500.00', 'supplier druk'],
    ])
        // Dated its entry date, keyed by the bill, an ordinary posting.
        ->and($request->entryDate->toDateString())->toBe('2026-11-10')
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe(['payables.bill', 'bill-1', 'approved'])
        ->and([BillApproved::SOURCE_TYPE, BillApproved::EVENT, BillApproved::PAYABLE])->toBe(['payables.bill', 'approved', 'payables.payable'])
        ->and($request->kind)->toBe(PostingKind::Normal)
        ->and($request->description)->toBe('Bill INV-101 from Druk Stationers: paper and a repair');
});
