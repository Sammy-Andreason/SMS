<?php

declare(strict_types=1);

namespace App\Modules\Banking\Parsers;

use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * One line of a bank statement as a parser read it: the bank's date, what it says, its reference if the format has
 * one, money in or money out (exactly one above nothing, the other nothing), and the running balance the bank printed
 * beside it, signed (below nothing when overdrawn), if the format has one; and the row of the file it was read from
 * (0 when it was not read from a file), by which a refusal names it.
 */
final readonly class ParsedLine
{
    public function __construct(
        public CarbonImmutable $date,
        public string $description,
        public ?string $reference,
        public Money $in,
        public Money $out,
        public ?Money $balance,
        public int $row = 0,
    ) {}
}
