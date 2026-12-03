<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Platform\Money\Money;

/**
 * Fee income tied to the books, per account (design 8.1, ARCHITECTURE 4.5; C14, review M1). Pure.
 *
 * expected(): what Fees says each account moved, signed as the books sign an income account: a head's income account
 * takes its charged less its cancelled; its concession account (a contra income) less its concessions. Heads share
 * accounts, and a head with nothing in the range still names its accounts (each at nothing), so an account that moved
 * in the books with no fee figures still prints its difference.
 *
 * differences(): each account's difference (Fees less the books) and their sum by size, so +X on one account and −X
 * on another never add up to nothing.
 */
final class IncomeTie
{
    /**
     * @param  array<string, array{charged: Money, cancelled: Money, conceded: Money}>  $figures  by head id
     * @param  array<string, array{income: string, concession: string}>  $accounts  every head's accounts, by head id
     * @return array<string, Money> account id => Fees' figure, in the heads' order
     */
    public static function expected(array $figures, array $accounts): array
    {
        $expected = [];
        foreach ($accounts as $headId => $head) {
            $expected[$head['income']] ??= Money::zero();
            $expected[$head['concession']] ??= Money::zero();
            $figure = $figures[$headId] ?? null;
            if ($figure !== null) {
                $expected[$head['income']] = $expected[$head['income']]->plus($figure['charged'])->minusAllowingNegative($figure['cancelled']);
                $expected[$head['concession']] = $expected[$head['concession']]->minusAllowingNegative($figure['conceded']);
            }
        }

        return $expected;
    }

    /**
     * @param  array<string, Money>  $expected  expected()
     * @param  array<string, Money>  $books  each account's net movement in the books, by account id
     * @return array{lines: array<string, array{fees: Money, books: Money, difference: Money}>, total: Money}
     */
    public static function differences(array $expected, array $books): array
    {
        $lines = [];
        $total = Money::zero();
        foreach ($expected as $accountId => $fees) {
            $inBooks = $books[$accountId] ?? Money::zero();
            $difference = $fees->minusAllowingNegative($inBooks);
            $lines[$accountId] = ['fees' => $fees, 'books' => $inBooks, 'difference' => $difference];
            $total = $total->plus($difference->isPositive() ? $difference : Money::zero()->minusAllowingNegative($difference));
        }

        return ['lines' => $lines, 'total' => $total];
    }
}
