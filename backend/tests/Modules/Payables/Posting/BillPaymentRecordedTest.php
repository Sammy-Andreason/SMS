<?php

declare(strict_types=1);

use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Payables\Posting\BillPaymentRecorded;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// P13, the accountant's worked example (design 4.4; D39): paying a supplier settles what the school owed them by the
// money that left the bank (or the cash box) and the tax deducted at source, which the school now owes the tax office
// until it is remitted. One credit line on the money account: the line a bank statement matches.

/**
 * @return list<array{string, string, string, ?string}>
 */
function p13Lines(PostingRequest $request): array
{
    return array_map(fn (PostingLine $line): array => [
        $line->account->isMapping ? "mapping {$line->account->value}" : "account {$line->account->value}",
        $line->side->name,
        $line->amount->format(),
        $line->party === null ? null : "{$line->party->kind->value} {$line->party->id}",
    ], $request->lines);
}

it('P13: paying Nu. 12,500 with Nu. 250 deducted debits payable 12,500 and credits the bank 12,250 and tax payable 250', function (): void {
    $request = BillPaymentRecorded::request('payment-1', 'druk', Money::ngultrum(12_250), Money::ngultrum(250), 'bank-1100', CarbonImmutable::parse('2026-11-14'), 'Voucher PV-2026-000001 to Druk Stationers');

    // Debit  Accounts payable (Druk Stationers)            Nu. 12,500.00
    // Credit Bank account 1                                Nu. 12,250.00
    // Credit Tax deducted at source payable                Nu. 250.00
    expect(p13Lines($request))->toBe([
        ['mapping payables.payable', 'Debit', 'Nu. 12,500.00', 'supplier druk'],
        ['account bank-1100', 'Credit', 'Nu. 12,250.00', null],
        ['mapping payables.tax_withheld', 'Credit', 'Nu. 250.00', null],
    ])
        ->and($request->entryDate->toDateString())->toBe('2026-11-14')
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe(['payables.bill_payment', 'payment-1', 'recorded'])
        ->and([BillPaymentRecorded::SOURCE_TYPE, BillPaymentRecorded::EVENT, BillPaymentRecorded::TAX_WITHHELD])->toBe(['payables.bill_payment', 'recorded', 'payables.tax_withheld'])
        ->and($request->kind)->toBe(PostingKind::Normal)
        ->and($request->description)->toBe('Voucher PV-2026-000001 to Druk Stationers');
});

it('P13: with nothing deducted there is no tax line', function (): void {
    $request = BillPaymentRecorded::request('payment-2', 'druk', Money::ngultrum(4_500), Money::zero(), 'cash-1010', CarbonImmutable::parse('2026-11-14'), 'Voucher PV-2026-000002 to Druk Stationers');

    expect(p13Lines($request))->toBe([
        ['mapping payables.payable', 'Debit', 'Nu. 4,500.00', 'supplier druk'],
        ['account cash-1010', 'Credit', 'Nu. 4,500.00', null],
    ]);
});
