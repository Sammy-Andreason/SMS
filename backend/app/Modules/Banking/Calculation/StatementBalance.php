<?php

declare(strict_types=1);

namespace App\Modules\Banking\Calculation;

use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\Parsers\ParsedLine;
use App\Platform\Money\Money;

/**
 * Whether a statement adds up (design 3.10; plan F2): the opening balance, plus every line's money in, less every
 * line's money out, is the closing balance, and each running balance the bank printed follows from the line before
 * it. An overdrawn balance counts below nothing.
 */
final class StatementBalance
{
    /**
     * @param  list<ParsedLine>  $lines
     */
    public static function agrees(Money $opening, BalanceSign $os, array $lines, Money $closing, BalanceSign $cs): bool
    {
        $balance = $os->signed($opening);
        foreach ($lines as $line) {
            $balance = $balance->plus($line->in)->minusAllowingNegative($line->out);
        }

        return $balance->equals($cs->signed($closing));
    }

    /**
     * The index of the first of $lines whose printed running balance is not the opening balance plus the money in,
     * less the money out, of every line up to it; a line with no balance printed is passed over. Null when every
     * printed balance follows (review M5: columns misread or swapped can still net to the closing balance).
     *
     * @param  list<ParsedLine>  $lines
     */
    public static function firstMismatch(Money $opening, BalanceSign $os, array $lines): ?int
    {
        $balance = $os->signed($opening);
        foreach ($lines as $index => $line) {
            $balance = $balance->plus($line->in)->minusAllowingNegative($line->out);
            if ($line->balance !== null && ! $line->balance->equals($balance)) {
                return $index;
            }
        }

        return null;
    }
}
