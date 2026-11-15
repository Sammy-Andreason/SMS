<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation\Input;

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

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why).
    public function __construct(string $id, FeePlan $plan, CarbonImmutable $coversFrom, CarbonImmutable $coversTo, CarbonImmutable $issueOn, CarbonImmutable $dueOn)
    {
        $this->id = $id;
        $this->plan = $plan;
        $this->coversFrom = $coversFrom;
        $this->coversTo = $coversTo;
        $this->issueOn = $issueOn;
        $this->dueOn = $dueOn;
    }
}
