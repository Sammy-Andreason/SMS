<?php

declare(strict_types=1);

namespace App\Modules\Banking\Calculation;

use App\Modules\Ledger\Contracts\Side;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A statement line as the matcher sees it (plan F3a): its id, the bank's date, its side on the bank's ledger account
 * (a debit for money in, a credit for money out), what is still to match (its amount less its unvoided matches) and
 * its reference key (ReferenceKey).
 */
final readonly class StatementLineView
{
    public function __construct(
        public string $id,
        public CarbonImmutable $date,
        public Side $side,
        public Money $remaining,
        public ?string $referenceKey,
    ) {}
}
