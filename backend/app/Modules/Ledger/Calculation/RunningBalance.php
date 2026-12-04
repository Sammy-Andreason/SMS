<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Calculation;

use App\Modules\Ledger\Contracts\AccountType;
use App\Platform\Money\Money;

/**
 * The general ledger's running balance (design 7.2): from the opening balance, each line's debit and credit moved
 * by the account's normal side (NormalSide), so the balance is positive on that side and negative against it. Pure.
 * One instance per run: over() reads the lines as they stream, and closing() is the balance after the last one read
 * (the opening balance before any).
 */
final class RunningBalance
{
    private Money $balance;

    public function __construct()
    {
        $this->balance = Money::zero();
    }

    /**
     * Each of $lines, keys kept, with its `balance` after it: `line` is the line as given, so a caller keeps every
     * field of it (PHPStan cannot type a shape merged into a template).
     *
     * @template TKey
     * @template TLine of array{debit: Money, credit: Money}
     *
     * @param  iterable<TKey, TLine>  $lines
     * @return iterable<TKey, array{line: TLine, balance: Money}>
     */
    public function over(AccountType $type, Money $opening, iterable $lines): iterable
    {
        $this->balance = $opening;

        foreach ($lines as $key => $line) {
            $this->balance = $this->balance->plus(NormalSide::net($type, $line['debit'], $line['credit']));

            yield $key => ['line' => $line, 'balance' => $this->balance];
        }
    }

    /** The balance after the last line read. */
    public function closing(): Money
    {
        return $this->balance;
    }

    /** A balance as the ledger shows it: against the account's normal side (below zero) in brackets. */
    public static function shown(Money $balance): string
    {
        return $balance->chhetrum < 0 ? '('.Money::zero()->minusAllowingNegative($balance)->format().')' : $balance->format();
    }
}
