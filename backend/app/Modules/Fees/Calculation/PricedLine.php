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
    public string $lineId;

    public Money $amount;

    // Not promoted: the assignments are statements the coverage sees, so the mutation run knows a test made one
    // (MutationScope::unexecutedFiles counts a file with no statement run as untested).
    public function __construct(string $lineId, Money $amount)
    {
        $this->lineId = $lineId;
        $this->amount = $amount;
    }
}
