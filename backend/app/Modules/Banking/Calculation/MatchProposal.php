<?php

declare(strict_types=1);

namespace App\Modules\Banking\Calculation;

use App\Modules\Banking\MatchMethod;
use App\Modules\Banking\MatchStatus;
use App\Platform\Money\Money;

/** A match the matcher would make (plan F3a): this much of a statement line against a journal line, how, and where it stands. */
final readonly class MatchProposal
{
    public function __construct(
        public string $statementLineId,
        public string $journalLineId,
        public Money $amount,
        public MatchMethod $method,
        public MatchStatus $status,
    ) {}
}
