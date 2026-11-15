<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation\Input;

use Carbon\CarbonImmutable;

/**
 * The school's fee settings generation reads (D53): the fees start month (`fees.start_month`; no month before it is
 * charged, and the once heads only for students who joined on or after it) and the days a late charge is given
 * (`fees.late_issue_due_days`).
 */
final readonly class FeesStart
{
    public CarbonImmutable $startMonth;

    public int $lateIssueDueDays;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why).
    public function __construct(CarbonImmutable $startMonth, int $lateIssueDueDays)
    {
        $this->startMonth = $startMonth;
        $this->lateIssueDueDays = $lateIssueDueDays;
    }
}
