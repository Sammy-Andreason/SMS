<?php

declare(strict_types=1);

use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\Posting\ChargeCancelled;
use App\Modules\Fees\Posting\OpeningArrears;
use App\Modules\Fees\Posting\OpeningCredit;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// P2 and P7, the accountant's worked examples (design 3.16, 4.4): what a student owed, or held in credit, in the old
// books on the switch-over date comes in against Opening balance equity (3900), in an opening journal. Neither is
// income nor money received. And the cancellation of an opening charge (controller ruling C14 M2): a correction of
// the opening balance, so it takes opening equity back, never fee income.

/**
 * The request's lines as [account, side, amount, party].
 *
 * @return list<array{string, string, string, string|null}>
 */
function openingLines(PostingRequest $request): array
{
    return array_map(fn (PostingLine $line): array => [
        $line->account->isMapping ? "mapping {$line->account->value}" : "account {$line->account->value}",
        $line->side->name,
        $line->amount->format(),
        $line->party === null ? null : "{$line->party->kind->value} {$line->party->id}",
    ], $request->lines);
}

it('P2 and P7 post with kind opening against opening balance equity', function (): void {
    $arrears = OpeningArrears::request('charge-1', 'student-1', Money::chhetrum(2_800_050), CarbonImmutable::parse('2027-01-01'), 'Opening balance: owed on 1 Jan 2027');

    // P2. Debit  Fees receivable (the student)   Nu. 28,000.50
    //     Credit Opening balance equity          Nu. 28,000.50
    expect(openingLines($arrears))->toBe([
        ['mapping fees.receivable', 'Debit', 'Nu. 28,000.50', PartyKind::Student->value.' student-1'],
        ['mapping ledger.opening_equity', 'Credit', 'Nu. 28,000.50', null],
    ])
        // Dated the switch-over date, keyed as the charge's issue is (P1's key: a charge has one journal), an opening.
        ->and($arrears->entryDate->toDateString())->toBe('2027-01-01')
        ->and([$arrears->sourceType, $arrears->sourceId, $arrears->sourceEvent])->toBe(['fees.charge', 'charge-1', 'issued'])
        ->and($arrears->kind)->toBe(PostingKind::Opening)
        ->and($arrears->description)->toBe('Opening balance: owed on 1 Jan 2027');

    $credit = OpeningCredit::request('payment-1', 'student-2', Money::ngultrum(6_000), CarbonImmutable::parse('2027-01-01'), 'Opening balance: OPN-2027-000001');

    // P7. Debit  Opening balance equity                  Nu. 6,000.00
    //     Credit Fees received in advance (the student)  Nu. 6,000.00
    expect(openingLines($credit))->toBe([
        ['mapping ledger.opening_equity', 'Debit', 'Nu. 6,000.00', null],
        ['mapping fees.advance', 'Credit', 'Nu. 6,000.00', PartyKind::Student->value.' student-2'],
    ])
        // Keyed as a payment's record is (P6's key), so a void reverses it as it reverses any payment.
        ->and($credit->entryDate->toDateString())->toBe('2027-01-01')
        ->and([$credit->sourceType, $credit->sourceId, $credit->sourceEvent])->toBe(['fees.payment', 'payment-1', 'recorded'])
        ->and($credit->kind)->toBe(PostingKind::Opening)
        ->and($credit->description)->toBe('Opening balance: OPN-2027-000001');
});

it('P4 of an opening charge takes opening equity back, never fee income', function (): void {
    $request = ChargeCancelled::opening('adjustment-1', 'student-1', Money::ngultrum(5_000), CarbonImmutable::parse('2027-03-20'), 'Cancelled: Opening balance');

    // Debit  Opening balance equity          Nu. 5,000.00
    // Credit Fees receivable (the student)   Nu. 5,000.00
    expect(openingLines($request))->toBe([
        ['mapping ledger.opening_equity', 'Debit', 'Nu. 5,000.00', null],
        ['mapping fees.receivable', 'Credit', 'Nu. 5,000.00', PartyKind::Student->value.' student-1'],
    ])
        // Dated the day it is cancelled and keyed as every adjustment's journal; an ordinary posting (opening equity
        // takes one: only accumulated surplus is kept to opening journals).
        ->and($request->entryDate->toDateString())->toBe('2027-03-20')
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe(['fees.adjustment', 'adjustment-1', 'applied'])
        ->and($request->kind)->toBe(PostingKind::Normal)
        ->and($request->description)->toBe('Cancelled: Opening balance');

    // of() picks by the charge's source: opening equity for an opening charge, the head's income account for any other.
    $on = CarbonImmutable::parse('2027-03-20');
    expect(ChargeCancelled::of(ChargeSource::Opening, 'adjustment-1', 'student-1', 'tuition-4100', Money::ngultrum(5_000), $on, 'Cancelled: Opening balance'))->toEqual($request);
    foreach ([ChargeSource::Schedule, ChargeSource::AdHoc, ChargeSource::Module] as $source) {
        expect(ChargeCancelled::of($source, 'adjustment-1', 'student-1', 'tuition-4100', Money::ngultrum(5_000), $on, 'Cancelled'))
            ->toEqual(ChargeCancelled::request('adjustment-1', 'student-1', 'tuition-4100', Money::ngultrum(5_000), $on, 'Cancelled'));
    }
});
