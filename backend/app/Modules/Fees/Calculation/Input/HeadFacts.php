<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation\Input;

use App\Modules\Fees\FeeAppliesTo;
use App\Modules\Fees\FeeBasis;

/** A fee head that may be generated (not archived; the caller leaves archived heads out), in the school's order. */
final readonly class HeadFacts
{
    public string $id;

    public FeeBasis $basis;

    public FeeAppliesTo $appliesTo;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why).
    public function __construct(string $id, FeeBasis $basis, FeeAppliesTo $appliesTo)
    {
        $this->id = $id;
        $this->basis = $basis;
        $this->appliesTo = $appliesTo;
    }
}
