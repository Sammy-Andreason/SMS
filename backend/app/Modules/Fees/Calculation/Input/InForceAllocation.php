<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation\Input;

use App\Platform\Money\Money;

/**
 * An allocation to a charge in force (fee_allocations releasing none and released by none, design 3.6), as a
 * cancellation plan reads it: what of a payment it put on the charge. A release takes it back whole (C9).
 */
final readonly class InForceAllocation
{
    public string $id;

    public Money $amount;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why).
    public function __construct(string $id, Money $amount)
    {
        $this->id = $id;
        $this->amount = $amount;
    }
}
