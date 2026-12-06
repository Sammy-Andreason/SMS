<?php

declare(strict_types=1);

namespace App\Modules\Banking\Calculation;

use App\Modules\Ledger\Contracts\MoneyLine;
use App\Platform\Money\Money;

/**
 * A journal line on the bank that a statement line may match (plan F3a): the line, what of it is not yet matched (its
 * amount less every unvoided match on it, proposals included, as the database counts them) and the reference key its
 * document carries (SourceReferences), if any.
 */
final readonly class Candidate
{
    public function __construct(
        public MoneyLine $line,
        public Money $remaining,
        public ?string $referenceKey,
    ) {}
}
