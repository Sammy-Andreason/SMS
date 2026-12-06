<?php

declare(strict_types=1);

namespace App\Modules\Banking\Parsers;

use App\Modules\Banking\BalanceSign;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * A bank statement as a parser read it: the period (its first and last line's dates), the opening and closing balances
 * (each an amount and its sign), and its lines in the file's order. A format with no opening or closing cell reads
 * no balances: they are null until the accountant's typed ones are given (withBalances(), ImportStatement).
 */
final readonly class ParsedStatement
{
    /**
     * @param  list<ParsedLine>  $lines
     */
    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public ?Money $opening,
        public ?BalanceSign $openingSign,
        public ?Money $closing,
        public ?BalanceSign $closingSign,
        public array $lines,
    ) {
        if (($opening === null) !== ($openingSign === null) || ($closing === null) !== ($closingSign === null) || ($opening === null) !== ($closing === null)) {
            throw new LogicException('A statement has both balances, each with its sign, or neither.');
        }
    }

    /** Whether the file gave both balances. */
    public function hasBalances(): bool
    {
        return $this->opening !== null;
    }

    /** This statement with the given balances in place of the file's (none). */
    public function withBalances(Money $opening, BalanceSign $openingSign, Money $closing, BalanceSign $closingSign): self
    {
        return new self($this->from, $this->to, $opening->abs(), $openingSign, $closing->abs(), $closingSign, $this->lines);
    }
}
