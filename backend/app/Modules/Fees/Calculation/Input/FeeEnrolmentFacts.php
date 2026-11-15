<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation\Input;

use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\PeriodKind;
use Carbon\CarbonImmutable;

/**
 * The fee side of the enrolment (design 3.5): the billing period, from the first of its first month to the last day
 * of its last, and its kind (not_billed charges nothing, R5).
 */
final readonly class FeeEnrolmentFacts
{
    public CarbonImmutable $billingFrom;

    public CarbonImmutable $billingTo;

    public PeriodKind $kind;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why). Dates are kept as
    // calendar days (CalendarDay), so the calculation compares days, never instants.
    public function __construct(CarbonImmutable $billingFrom, CarbonImmutable $billingTo, PeriodKind $kind)
    {
        $this->billingFrom = CalendarDay::of($billingFrom);
        $this->billingTo = CalendarDay::of($billingTo);
        $this->kind = $kind;
    }
}
