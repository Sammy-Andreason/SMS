<?php

declare(strict_types=1);

namespace App\Modules\Banking\Calculation;

use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\Parsers\ParsedLine;
use App\Platform\Money\Money;

/**
 * Whether a statement adds up (design 3.10; plan F2): the opening balance, plus every line's money in, less every
 * line's money out, is the closing balance. An overdrawn balance counts below nothing.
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
}
