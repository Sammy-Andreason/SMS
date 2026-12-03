<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A charge of a student with something still owed on it (design 3.8), as the Allocator orders it: its due day, its
 * fee head's position (Tuition first, D15), and what is outstanding (Queries\Outstanding: its amount less the
 * adjustments and allocations in force); and its description, which the payment form shows (the Allocator ignores
 * it).
 */
final readonly class OpenCharge
{
    public string $chargeId;

    public CarbonImmutable $dueOn;

    public int $headPosition;

    public Money $outstanding;

    public string $description;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why).
    public function __construct(string $chargeId, CarbonImmutable $dueOn, int $headPosition, Money $outstanding, string $description)
    {
        $this->chargeId = $chargeId;
        $this->dueOn = $dueOn;
        $this->headPosition = $headPosition;
        $this->outstanding = $outstanding;
        $this->description = $description;
    }
}
