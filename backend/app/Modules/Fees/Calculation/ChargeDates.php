<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Modules\Fees\Calculation\Input\InstalmentFacts;
use Carbon\CarbonImmutable;

/**
 * The days a charge of an instalment made on $asOf is issued and due (design 3.7, D53). Issued on the instalment's
 * issue day when that day is open (on or after the earliest open day; with none open, today), else today. Due on
 * the instalment's due day; when made after its issue day, on the later of that and today plus the late-issue days,
 * so a charge is never overdue on the day it is made.
 */
final readonly class ChargeDates
{
    public CarbonImmutable $issuedOn;

    public CarbonImmutable $dueOn;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why).
    private function __construct(CarbonImmutable $issuedOn, CarbonImmutable $dueOn)
    {
        $this->issuedOn = $issuedOn;
        $this->dueOn = $dueOn;
    }

    /** All days are calendar days (CalendarDay). */
    public static function for(InstalmentFacts $instalment, CarbonImmutable $asOf, ?CarbonImmutable $earliestOpenDate, int $lateIssueDueDays): self
    {
        $open = $earliestOpenDate !== null && ! $instalment->issueOn->lessThan($earliestOpenDate);
        $late = $asOf->greaterThan($instalment->issueOn);

        return new self(
            $open ? $instalment->issueOn : $asOf,
            $late ? max($instalment->dueOn, $asOf->addDays($lateIssueDueDays)) : $instalment->dueOn,
        );
    }
}
