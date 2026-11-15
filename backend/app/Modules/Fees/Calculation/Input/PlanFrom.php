<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation\Input;

use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\FeePlan;
use Carbon\CarbonImmutable;

/** One row of the fee enrolment's plan history (fee_enrolment_plans): $plan from the first of month $from. */
final readonly class PlanFrom
{
    public FeePlan $plan;

    public CarbonImmutable $from;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why). Dates are kept as
    // calendar days (CalendarDay), so the calculation compares days, never instants.
    public function __construct(FeePlan $plan, CarbonImmutable $from)
    {
        $this->plan = $plan;
        $this->from = CalendarDay::of($from);
    }
}
