<?php

declare(strict_types=1);

use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Payables\Posting\OpeningBill;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// P12, the accountant's worked example (design 3.16, 4.4; D46): a bill the school owed a supplier in the old books,
// brought in at the switch-over. Opening balance equity is debited and accounts payable credited for the supplier:
// what was owed then, never an expense of these books. An opening journal, dated the switch-over date, keyed as the
// bill's approval so it posts once and its void reverses it.

it('P12: an unpaid bill of Nu. 30,000 at switch-over debits opening equity and credits accounts payable for the supplier', function (): void {
    $request = OpeningBill::request('bill-1', 'druk', Money::ngultrum(30_000), CarbonImmutable::parse('2026-11-01'), 'Opening bill OLD-9 from Druk Stationers: uniform cloth');

    // Debit  Opening balance equity (3900)             Nu. 30,000.00
    // Credit Accounts payable (Druk Stationers)        Nu. 30,000.00
    expect(array_map(fn (PostingLine $line): array => [
        $line->account->isMapping ? "mapping {$line->account->value}" : "account {$line->account->value}",
        $line->side->name,
        $line->amount->format(),
        $line->party === null ? null : "{$line->party->kind->value} {$line->party->id}",
    ], $request->lines))->toBe([
        ['mapping ledger.opening_equity', 'Debit', 'Nu. 30,000.00', null],
        ['mapping payables.payable', 'Credit', 'Nu. 30,000.00', 'supplier druk'],
    ])
        ->and($request->entryDate->toDateString())->toBe('2026-11-01')
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe(['payables.bill', 'bill-1', 'approved'])
        ->and($request->kind)->toBe(PostingKind::Opening)
        ->and($request->description)->toBe('Opening bill OLD-9 from Druk Stationers: uniform cloth');
});
