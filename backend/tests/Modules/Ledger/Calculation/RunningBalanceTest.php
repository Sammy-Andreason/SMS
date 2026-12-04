<?php

declare(strict_types=1);

use App\Modules\Ledger\Calculation\RunningBalance;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Support\LedgerText;
use App\Platform\Money\Money;

/*
 * The general ledger's running balance (design 7.2): each line's balance after it, signed by the account's normal
 * side, starting from the opening balance; a balance against the normal side is shown in brackets.
 */

/**
 * A line of $debit and $credit ngultrum, with a key the running balance must carry through.
 *
 * @return array{journal_no: string, debit: Money, credit: Money}
 */
function runningLine(string $no, int $debit, int $credit): array
{
    return ['journal_no' => $no, 'debit' => Money::ngultrum($debit), 'credit' => Money::ngultrum($credit)];
}

it('an expense of 500 then 300 then a credit of 200 reads 500, 800, 600', function (): void {
    $running = new RunningBalance;

    $lines = [];
    foreach ($running->over(AccountType::Expense, Money::zero(), [runningLine('JV-1', 500, 0), runningLine('JV-2', 300, 0), runningLine('JV-3', 0, 200)]) as $key => ['line' => $line, 'balance' => $balance]) {
        $lines[$key] = [$line['journal_no'], $line['debit']->format(), $balance->format()];
    }

    // Each line comes back whole, under its key, with its balance.
    expect($lines)->toBe([
        ['JV-1', 'Nu. 500.00', 'Nu. 500.00'],
        ['JV-2', 'Nu. 300.00', 'Nu. 800.00'],
        ['JV-3', 'Nu. 0.00', 'Nu. 600.00'],
    ])->and($running->closing()->format())->toBe('Nu. 600.00');

    // From an opening balance; with no lines the closing balance is the opening one.
    $fromOpening = new RunningBalance;
    $balances = array_map(fn (array $line): string => $line['balance']->format(), iterator_to_array($fromOpening->over(AccountType::Asset, Money::ngultrum(100), [runningLine('JV-4', 0, 250)])));
    expect($balances)->toBe(['-Nu. 150.00'])
        ->and($fromOpening->closing()->format())->toBe('-Nu. 150.00');

    $empty = new RunningBalance;
    expect(iterator_to_array($empty->over(AccountType::Expense, Money::ngultrum(70), [])))->toBe([])
        ->and($empty->closing()->format())->toBe('Nu. 70.00')
        ->and((new RunningBalance)->closing()->format())->toBe('Nu. 0.00');
});

it('a liability account runs on the credit side', function (): void {
    $running = new RunningBalance;

    $balances = [];
    foreach ($running->over(AccountType::Liability, Money::ngultrum(1000), [runningLine('JV-1', 0, 400), runningLine('JV-2', 1600, 0)]) as ['balance' => $balance]) {
        $balances[] = $balance->format();
    }

    // Credits raise a liability, debits lower it: 1,000 + 400, then 1,400 - 1,600 is 200 against its normal side.
    expect($balances)->toBe(['Nu. 1,400.00', '-Nu. 200.00'])
        ->and($running->closing()->format())->toBe('-Nu. 200.00')
        // Shown in brackets when against the normal side; as it is otherwise, zero included.
        ->and(LedgerText::balance($running->closing()))->toBe('(Nu. 200.00)')
        ->and(LedgerText::balance(Money::ngultrum(1400)))->toBe('Nu. 1,400.00')
        ->and(LedgerText::balance(Money::zero()))->toBe('Nu. 0.00')
        ->and(LedgerText::balance(Money::chhetrum(-1)))->toBe('(Nu. 0.01)');
});
