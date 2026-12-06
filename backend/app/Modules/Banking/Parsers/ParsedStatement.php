<?php

declare(strict_types=1);

namespace App\Modules\Banking\Parsers;

use Carbon\CarbonImmutable;

/**
 * A bank statement as a parser read it: the period (its first and last line's dates), the balances when the file
 * gives them (a format with no balance cells reads none: the accountant's typed ones are put in by withBalances(),
 * ImportStatement), and its lines in the file's order.
 */
final readonly class ParsedStatement
{
    /**
     * @param  list<ParsedLine>  $lines
     */
    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public ?StatementBalances $balances,
        public array $lines,
    ) {}

    /** This statement with $balances in place of the file's (none). */
    public function withBalances(StatementBalances $balances): self
    {
        return new self($this->from, $this->to, $balances, $this->lines);
    }
}
