<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation\Input;

use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\FeePlan;
use Carbon\CarbonImmutable;

/**
 * One row of the year's fee calendar (fee_plan_instalments, design 3.3): the months it covers, from the first of
 * $coversFrom's month to the last day of $coversTo's, and the days it is issued and due.
 */
final readonly class InstalmentFacts
{
    public string $id;

    public FeePlan $plan;

    public CarbonImmutable $coversFrom;

    public CarbonImmutable $coversTo;

    public CarbonImmutable $issueOn;

    public CarbonImmutable $dueOn;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why). Dates are kept as
    // calendar days (CalendarDay), so the calculation compares days, never instants.
    public function __construct(string $id, FeePlan $plan, CarbonImmutable $coversFrom, CarbonImmutable $coversTo, CarbonImmutable $issueOn, CarbonImmutable $dueOn)
    {
        $this->id = $id;
        $this->plan = $plan;
        $this->coversFrom = CalendarDay::of($coversFrom);
        $this->coversTo = CalendarDay::of($coversTo);
        $this->issueOn = CalendarDay::of($issueOn);
        $this->dueOn = CalendarDay::of($dueOn);
    }
}
