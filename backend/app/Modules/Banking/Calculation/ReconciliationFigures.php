<?php

declare(strict_types=1);

namespace App\Modules\Banking\Calculation;

use App\Modules\Banking\BalanceSign;
use App\Platform\Money\Money;

/**
 * A bank reconciliation's figures as of a day (design 3.10; plan F4): the books' balance of the bank less the receipts
 * not yet on the statement, plus the payments not yet on it (the books adjusted), against the statement's balance less
 * the statement's money in not yet in the books, plus its money out not yet in them (the statement adjusted). The two
 * must agree; the difference is the books' adjusted figure less the statement's. Pure: the caller reads every figure.
 */
final class ReconciliationFigures
{
    /**
     * $ledgerBalance is signed (below nothing when the books show the bank overdrawn); $statementBalance is the size of
     * the statement's balance and $sign its sign. Each other amount is a size. `difference` is the size of the
     * difference and `difference_sign` says which way it lies: 1 when the books' adjusted figure is above the
     * statement's, -1 when below, 0 when they agree.
     *
     * @return array{adjusted_ledger: Money, adjusted_statement: Money, difference: Money, difference_sign: int}
     */
    public static function of(Money $ledgerBalance, Money $unclearedIn, Money $unclearedOut, Money $statementBalance, BalanceSign $sign, Money $unmatchedStatementIn, Money $unmatchedStatementOut): array
    {
        $adjustedLedger = $ledgerBalance->minusAllowingNegative($unclearedIn)->plus($unclearedOut);
        $adjustedStatement = $sign->signed($statementBalance)->minusAllowingNegative($unmatchedStatementIn)->plus($unmatchedStatementOut);
        $difference = $adjustedLedger->minusAllowingNegative($adjustedStatement);

        return [
            'adjusted_ledger' => $adjustedLedger,
            'adjusted_statement' => $adjustedStatement,
            'difference' => $difference->abs(),
            'difference_sign' => $difference->compare(Money::zero()),
        ];
    }

    /**
     * $figures (ReconciliationReads::figures()) as the Reconcile screen and the reconciliation statement show them, in
     * order, by their words' key (`banking.reports.statement.*`); the difference signed: the books adjusted less the
     * statement adjusted (phase F cleanup 9).
     *
     * @param  array{ledger: Money, uncleared_in: Money, uncleared_out: Money, adjusted_ledger: Money, statement: Money, unmatched_in: Money, unmatched_out: Money, adjusted_statement: Money}  $figures
     * @return array<string, Money>
     */
    public static function lines(array $figures): array
    {
        return [
            'banking.reports.statement.books_balance' => $figures['ledger'],
            'banking.reports.statement.less_receipts' => $figures['uncleared_in'],
            'banking.reports.statement.add_payments' => $figures['uncleared_out'],
            'banking.reports.statement.books_adjusted' => $figures['adjusted_ledger'],
            'banking.reports.statement.statement_balance' => $figures['statement'],
            'banking.reports.statement.less_statement_in' => $figures['unmatched_in'],
            'banking.reports.statement.add_statement_out' => $figures['unmatched_out'],
            'banking.reports.statement.statement_adjusted' => $figures['adjusted_statement'],
            'banking.reports.statement.difference' => $figures['adjusted_ledger']->minusAllowingNegative($figures['adjusted_statement']),
        ];
    }
}
