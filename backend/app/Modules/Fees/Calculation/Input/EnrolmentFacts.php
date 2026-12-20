<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation\Input;

use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\People\EnrolmentStatus;
use Carbon\CarbonImmutable;

/**
 * The People enrolment as ExpectedCharges reads it (design 3.7): its status, the day the
 * student joined and the day they left, their class (the price list's class line), and whether this is the
 * student's first enrolment at the school (the admission fee, D10). And the fixed last day, in the enrolment's year,
 * to earn a discount by paying in time, where the school has set one (`fees.plan_discount.last_day`,
 * OfferLastDay): null, the default, leaves each offer its plan's days from the day the charge is made.
 */
final readonly class EnrolmentFacts
{
    public EnrolmentStatus $status;

    public CarbonImmutable $joinedOn;

    public ?CarbonImmutable $leftOn;

    public string $classId;

    public bool $isFirstEnrolment;

    public ?CarbonImmutable $offerLastDay;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why). Dates are kept as
    // calendar days (CalendarDay), so the calculation compares days, never instants.
    public function __construct(EnrolmentStatus $status, CarbonImmutable $joinedOn, ?CarbonImmutable $leftOn, string $classId, bool $isFirstEnrolment, ?CarbonImmutable $offerLastDay = null)
    {
        $this->status = $status;
        $this->joinedOn = CalendarDay::of($joinedOn);
        $this->leftOn = CalendarDay::orNull($leftOn);
        $this->classId = $classId;
        $this->isFirstEnrolment = $isFirstEnrolment;
        $this->offerLastDay = CalendarDay::orNull($offerLastDay);
    }
}
