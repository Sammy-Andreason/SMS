<?php

declare(strict_types=1);

namespace App\Modules\Banking\Parsers;

use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\Calculation\StatementBalance;
use App\Platform\Money\Money;

/**
 * A statement's opening and closing balances, each its size and its sign (credit or overdrawn), as the file gives them
 * or as the accountant typed them on the import form.
 */
final readonly class StatementBalances
{
    public Money $opening;

    public Money $closing;

    public function __construct(Money $opening, public BalanceSign $openingSign, Money $closing, public BalanceSign $closingSign)
    {
        $this->opening = $opening->abs();
        $this->closing = $closing->abs();
    }

    /**
     * Whether the opening balance, plus $lines' money in, less their money out, is the closing balance.
     *
     * @param  list<ParsedLine>  $lines
     */
    public function agree(array $lines): bool
    {
        return StatementBalance::agrees($this->opening, $this->openingSign, $lines, $this->closing, $this->closingSign);
    }

    /**
     * The first of $lines whose printed running balance does not follow from the opening balance and the lines before
     * it, or null.
     *
     * @param  list<ParsedLine>  $lines
     */
    public function firstMismatch(array $lines): ?ParsedLine
    {
        $index = StatementBalance::firstMismatch($this->opening, $this->openingSign, $lines);

        return $index === null ? null : $lines[$index];
    }
}
