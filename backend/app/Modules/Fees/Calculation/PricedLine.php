<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Platform\Money\Money;

/**
 * The price PriceBook found for a head, a class and a month: the schedule line it came from (a charge keeps it as
 * its snapshot by reference, design 3.6) and its amount, one month's price for a plan head, the whole for a once head.
 */
final readonly class PricedLine
{
    public function __construct(public string $lineId, public Money $amount) {}
}
