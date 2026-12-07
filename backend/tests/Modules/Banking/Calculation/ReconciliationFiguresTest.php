<?php

declare(strict_types=1);

use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\Calculation\ReconciliationFigures;
use App\Platform\Money\Money;

/*
 * A bank reconciliation's figures (plan F4): the books' balance less the receipts not yet on the statement, plus the
 * payments not yet on it, against the statement's balance less the statement's money in not yet in the books, plus its
 * money out not yet in them. The two must agree.
 */

function rfNu(int $ngultrum): Money
{
    return Money::ngultrum($ngultrum);
}

it('ledger 250,000, a receipt of 14,000 not yet banked and a cheque of 6,000 not yet presented agree with a statement of 242,000', function (): void {
    $figures = ReconciliationFigures::of(rfNu(250_000), rfNu(14_000), rfNu(6_000), rfNu(242_000), BalanceSign::Credit, Money::zero(), Money::zero());

    expect($figures['adjusted_ledger']->equals(rfNu(242_000)))->toBeTrue()
        ->and($figures['adjusted_statement']->equals(rfNu(242_000)))->toBeTrue()
        ->and($figures['difference']->isZero())->toBeTrue()
        ->and($figures['difference_sign'])->toBe(0);
});

it('takes the statement lines not yet in the books from the statement side, and shows a difference with its sign', function (): void {
    // A bank charge of 150 on the statement, not yet in the books: the statement's 241,850 is 242,000 once it is added back.
    $agree = ReconciliationFigures::of(rfNu(250_000), rfNu(14_000), rfNu(6_000), rfNu(241_850), BalanceSign::Credit, Money::zero(), rfNu(150));
    // Interest of 40 not yet in the books, on a statement of 242,040.
    $interest = ReconciliationFigures::of(rfNu(250_000), rfNu(14_000), rfNu(6_000), rfNu(242_040), BalanceSign::Credit, rfNu(40), Money::zero());
    $booksOver = ReconciliationFigures::of(rfNu(250_000), Money::zero(), Money::zero(), rfNu(249_000), BalanceSign::Credit, Money::zero(), Money::zero());
    $booksUnder = ReconciliationFigures::of(rfNu(250_000), Money::zero(), Money::zero(), rfNu(250_500), BalanceSign::Credit, Money::zero(), Money::zero());

    expect($agree['adjusted_statement']->equals(rfNu(242_000)))->toBeTrue()
        ->and($agree['difference']->isZero())->toBeTrue()
        ->and($interest['difference']->isZero())->toBeTrue()
        ->and($booksOver['difference']->equals(rfNu(1_000)))->toBeTrue()
        ->and($booksOver['difference_sign'])->toBe(1)
        ->and($booksUnder['difference']->equals(rfNu(500)))->toBeTrue()
        ->and($booksUnder['difference_sign'])->toBe(-1);
});

it('reads an overdrawn statement below nothing, against a ledger balance below nothing', function (): void {
    $overdrawn = ReconciliationFigures::of(Money::zero()->minusAllowingNegative(rfNu(3_000)), Money::zero(), rfNu(1_000), rfNu(2_000), BalanceSign::Overdrawn, Money::zero(), Money::zero());
    $wrongSign = ReconciliationFigures::of(Money::zero()->minusAllowingNegative(rfNu(3_000)), Money::zero(), rfNu(1_000), rfNu(2_000), BalanceSign::Credit, Money::zero(), Money::zero());

    expect($overdrawn['adjusted_ledger']->equals(Money::zero()->minusAllowingNegative(rfNu(2_000))))->toBeTrue()
        ->and($overdrawn['difference']->isZero())->toBeTrue()
        ->and($wrongSign['difference']->equals(rfNu(4_000)))->toBeTrue()
        ->and($wrongSign['difference_sign'])->toBe(-1);
});

it('lists every figure as the screen and the statement show it, in order, the difference signed', function (): void {
    $lines = ReconciliationFigures::lines([
        'ledger' => rfNu(250_000), 'uncleared_in' => rfNu(14_000), 'uncleared_out' => rfNu(6_000), 'adjusted_ledger' => rfNu(242_000),
        'statement' => rfNu(242_700), 'unmatched_in' => rfNu(40), 'unmatched_out' => rfNu(150), 'adjusted_statement' => rfNu(242_810),
    ]);

    expect(array_map(fn (Money $amount): string => $amount->formatShort(), $lines))->toBe([
        'banking.reports.statement.books_balance' => '250,000',
        'banking.reports.statement.less_receipts' => '14,000',
        'banking.reports.statement.add_payments' => '6,000',
        'banking.reports.statement.books_adjusted' => '242,000',
        'banking.reports.statement.statement_balance' => '242,700',
        'banking.reports.statement.less_statement_in' => '40',
        'banking.reports.statement.add_statement_out' => '150',
        'banking.reports.statement.statement_adjusted' => '242,810',
        'banking.reports.statement.difference' => '-810',
    ]);
});
