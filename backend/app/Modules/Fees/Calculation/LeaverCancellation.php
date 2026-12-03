<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * What a leaver's settlement cancels of one charge (LeaverSettlement): its months from $fromMonth to its last, or an
 * $amount of its gross (on a charge that cannot be cancelled by month, or one whose first month cancelled is paid in
 * part: its unpaid part goes too, review I5). Exactly one of the two is set. $leavingFrom is the settlement's mark,
 * the first month it takes, whole or in part (review I3); an amount's concessions are written again by share
 * (CancellationPlan, $byShare). $leavingTo, when set, is the mark's last month: a returned student's months away
 * (LeaverSettlement::away(), C11 M6).
 */
final readonly class LeaverCancellation
{
    public string $chargeId;

    public ?Money $amount;

    public ?CarbonImmutable $fromMonth;

    public CarbonImmutable $leavingFrom;

    public ?CarbonImmutable $leavingTo;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why).
    public function __construct(string $chargeId, ?Money $amount, ?CarbonImmutable $fromMonth, CarbonImmutable $leavingFrom, ?CarbonImmutable $leavingTo = null)
    {
        $this->chargeId = $chargeId;
        $this->amount = $amount;
        $this->fromMonth = $fromMonth;
        $this->leavingFrom = $leavingFrom;
        $this->leavingTo = $leavingTo;
    }
}
