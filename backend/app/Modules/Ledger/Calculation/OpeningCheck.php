<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Calculation;

use App\Platform\Money\Money;

/**
 * The opening trial balance check (design 3.16; plan L4, M11). Pure. Each figure is read as a debit balance: debits
 * less credits, so a credit balance is below zero. `difference` is what the old books hold that the system does not
 * yet (typed less system): for a control account, what is still to enter through its module's opening documents.
 */
final class OpeningCheck
{
    /**
     * One row per account typed or held by the system with anything on it: the accounts of $typed in its order, then
     * those only the system holds (marked not control: the caller names every account it knows in $typed).
     *
     * @param  array<string, array{debit: Money, credit: Money, is_control: bool}>  $typed  by account id
     * @param  array<string, array{debit: Money, credit: Money}>  $system  by account id
     * @return list<array{account_id: string, typed: Money, system: Money, difference: Money, is_control: bool}>
     */
    public static function rows(array $typed, array $system): array
    {
        $rows = [];
        foreach ([...array_keys($typed), ...array_keys(array_diff_key($system, $typed))] as $accountId) {
            $accountId = (string) $accountId;
            $typedBalance = isset($typed[$accountId]) ? self::balance($typed[$accountId]) : Money::zero();
            $systemBalance = isset($system[$accountId]) ? self::balance($system[$accountId]) : Money::zero();
            if ($typedBalance->isZero() && $systemBalance->isZero()) {
                continue;
            }
            $rows[] = [
                'account_id' => $accountId,
                'typed' => $typedBalance,
                'system' => $systemBalance,
                'difference' => $typedBalance->minusAllowingNegative($systemBalance),
                'is_control' => $typed[$accountId]['is_control'] ?? false,
            ];
        }

        return $rows;
    }

    /**
     * What is left on Opening balance equity, either way: nothing only when its balance is nothing, which it must be
     * before the first month is closed.
     */
    public static function left(Money $openingEquityBalance): Money
    {
        return $openingEquityBalance->isPositive() || $openingEquityBalance->isZero()
            ? $openingEquityBalance
            : Money::zero()->minusAllowingNegative($openingEquityBalance);
    }

    /**
     * How many of $rows differ: accounts whose typed figure the system does not hold yet.
     *
     * @param  list<array{account_id: string, typed: Money, system: Money, difference: Money, is_control: bool}>  $rows
     */
    public static function differing(array $rows): int
    {
        return count(array_filter($rows, fn (array $row): bool => ! $row['difference']->isZero()));
    }

    /**
     * Whether the opening balances are settled (review I-1, for G4's close check): every row agrees AND nothing is
     * left on Opening balance equity. 3900 at nothing alone does not prove it, as two errors can cancel there (a
     * typed trial balance out by an amount and a control account short by the same).
     *
     * @param  list<array{account_id: string, typed: Money, system: Money, difference: Money, is_control: bool}>  $rows
     */
    public static function settled(array $rows, Money $openingEquityBalance): bool
    {
        return self::differing($rows) === 0 && $openingEquityBalance->isZero();
    }

    /** @param  array{debit: Money, credit: Money}  $sides */
    private static function balance(array $sides): Money
    {
        return $sides['debit']->minusAllowingNegative($sides['credit']);
    }
}
