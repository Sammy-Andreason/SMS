<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A payment line of a student with money still held in advance (design 3.8, D16), as Allocator::applyAdvance takes
 * it: the line, its payment and the day that payment was received (oldest first), and what of the line is not on a
 * charge (Queries\Outstanding: its amount less its allocations in force).
 */
final readonly class HeldAdvance
{
    public string $lineId;

    public string $paymentId;

    public CarbonImmutable $receivedOn;

    public Money $held;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why).
    public function __construct(string $lineId, string $paymentId, CarbonImmutable $receivedOn, Money $held)
    {
        $this->lineId = $lineId;
        $this->paymentId = $paymentId;
        $this->receivedOn = $receivedOn;
        $this->held = $held;
    }
}
