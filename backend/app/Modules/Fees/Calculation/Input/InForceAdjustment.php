<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation\Input;

use App\Modules\Fees\AdjustmentKind;
use App\Platform\Money\Money;

/**
 * An adjustment of a charge in force (fee_charge_adjustments reversing none and reversed by none, design 3.6), as a
 * cancellation plan reads it: its kind, its amount and, for a concession, the concession it applied.
 */
final readonly class InForceAdjustment
{
    public string $id;

    public AdjustmentKind $kind;

    public Money $amount;

    public ?string $concessionId;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why).
    public function __construct(string $id, AdjustmentKind $kind, Money $amount, ?string $concessionId = null)
    {
        $this->id = $id;
        $this->kind = $kind;
        $this->amount = $amount;
        $this->concessionId = $concessionId;
    }
}
