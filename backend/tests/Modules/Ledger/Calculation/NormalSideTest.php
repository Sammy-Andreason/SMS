<?php

declare(strict_types=1);

use App\Modules\Ledger\Calculation\NormalSide;
use App\Modules\Ledger\Contracts\AccountType;
use App\Platform\Money\Money;

/*
 * An account's movement signed by its normal side (C14 review M1): debit for an asset or an expense, credit otherwise.
 */

it('signs a movement by the account type\'s normal side', function (AccountType $type, bool $debitNormal): void {
    $debit = Money::ngultrum(300);
    $credit = Money::ngultrum(100);

    expect(NormalSide::isDebit($type))->toBe($debitNormal)
        ->and(NormalSide::net($type, $debit, $credit)->format())->toBe($debitNormal ? 'Nu. 200.00' : '-Nu. 200.00')
        ->and(NormalSide::net($type, $credit, $debit)->format())->toBe($debitNormal ? '-Nu. 200.00' : 'Nu. 200.00');
})->with([
    'asset' => [AccountType::Asset, true],
    'expense' => [AccountType::Expense, true],
    'liability' => [AccountType::Liability, false],
    'equity' => [AccountType::Equity, false],
    'income' => [AccountType::Income, false],
]);
