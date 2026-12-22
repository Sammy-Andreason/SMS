<?php

declare(strict_types=1);

use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Posting\OpeningDeposit;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

// P25, the accountant's worked example (pilot plan B2.3; the pilot spec's P19): a security deposit the school already
// held in the old books on the switch-over date. No money comes in now, so no bank line: the deposit is brought in
// against Opening balance equity, as opening arrears and credits are, and Security deposits held is credited for the
// student, who will be owed it back.

it('P25: an opening deposit of Nu. 12,500 debits Opening balance equity and credits Security deposits held for the student', function (): void {
    $request = OpeningDeposit::request('deposit-1', 'pema', Money::ngultrum(12_500), CarbonImmutable::parse('2026-03-01'), 'Opening balance: security deposit OPN-2026-000001');

    // Debit  Opening balance equity (3900)                 Nu. 12,500.00
    // Credit Security deposits held (Pema)                 Nu. 12,500.00
    expect(array_map(fn (PostingLine $line): array => [
        $line->account->isMapping ? "mapping {$line->account->value}" : "account {$line->account->value}",
        $line->side->name,
        $line->amount->format(),
        $line->party === null ? null : "{$line->party->kind->value} {$line->party->id}",
    ], $request->lines))->toBe([
        ['mapping ledger.opening_equity', 'Debit', 'Nu. 12,500.00', null],
        ['mapping fees.deposit', 'Credit', 'Nu. 12,500.00', 'student pema'],
    ])
        // Dated the switch-over date, keyed as a deposit received is (so VoidDeposit reverses either), an opening journal.
        ->and($request->entryDate->toDateString())->toBe('2026-03-01')
        ->and([$request->sourceType, $request->sourceId, $request->sourceEvent])->toBe([DepositReceived::SOURCE_TYPE, 'deposit-1', DepositReceived::EVENT])
        ->and($request->kind)->toBe(PostingKind::Opening)
        ->and($request->description)->toBe('Opening balance: security deposit OPN-2026-000001');
});
