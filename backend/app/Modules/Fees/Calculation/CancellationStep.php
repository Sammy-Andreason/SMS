<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Modules\Fees\CancellationStepKind;
use App\Platform\Money\Money;

/**
 * One step of a cancellation plan (CancellationPlan): its kind, what it is about (the allocation released, the
 * adjustment reversed, the concession written again; none for the cancellation itself) and its amount.
 */
final readonly class CancellationStep
{
    public CancellationStepKind $kind;

    public ?string $id;

    public Money $amount;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why).
    public function __construct(CancellationStepKind $kind, ?string $id, Money $amount)
    {
        $this->kind = $kind;
        $this->id = $id;
        $this->amount = $amount;
    }
}
