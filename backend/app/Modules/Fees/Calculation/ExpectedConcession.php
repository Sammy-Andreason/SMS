<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Platform\Money\Money;

/**
 * A concession adjustment to write with a new charge (design 3.6, 3.7): the approved concession and how much it takes
 * off (ConcessionAmount, capped at what the concessions before it left of the charge).
 */
final readonly class ExpectedConcession
{
    public string $concessionId;

    public Money $amount;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why).
    public function __construct(string $concessionId, Money $amount)
    {
        $this->concessionId = $concessionId;
        $this->amount = $amount;
    }
}
