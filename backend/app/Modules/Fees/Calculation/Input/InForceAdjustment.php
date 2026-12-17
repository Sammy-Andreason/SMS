<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation\Input;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * An adjustment of a charge in force (fee_charge_adjustments reversing none and reversed by none, design 3.6), as a
 * cancellation plan reads it: its kind, its amount and, for a concession, the concession it applied; for a re-issue's
 * cancellation of the months away, the last month it took ($leavingTo: a middle range, C11 fix round 2); and, for a
 * cancellation whose months are known, the first of them ($monthsFrom: a cancellation by month, or a cheaper price
 * correction's, spread evenly from it to $leavingTo or the charge's last month; C11 re-review Q2); and a leaver's
 * settlement's mark, its first month ($leavingFrom: where a returned student's months away start, C11 M6); and whether
 * it is a re-issue's cancellation of the months away ($reissue: CancelCharge::rework() marks them to `leaving_to` and
 * keeps no `left_on`, which a settlement's and Settle the months away's marks always keep; owner decision D1).
 */
final readonly class InForceAdjustment
{
    public string $id;

    public AdjustmentKind $kind;

    public Money $amount;

    public ?string $concessionId;

    public ?CarbonImmutable $leavingTo;

    public ?CarbonImmutable $monthsFrom;

    public ?CarbonImmutable $leavingFrom;

    public bool $reissue;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why).
    public function __construct(string $id, AdjustmentKind $kind, Money $amount, ?string $concessionId = null, ?CarbonImmutable $leavingTo = null, ?CarbonImmutable $monthsFrom = null, ?CarbonImmutable $leavingFrom = null, bool $reissue = false)
    {
        $this->id = $id;
        $this->kind = $kind;
        $this->amount = $amount;
        $this->concessionId = $concessionId;
        $this->leavingTo = CalendarDay::orNull($leavingTo);
        $this->monthsFrom = CalendarDay::orNull($monthsFrom);
        $this->leavingFrom = CalendarDay::orNull($leavingFrom);
        $this->reissue = $reissue;
    }
}
