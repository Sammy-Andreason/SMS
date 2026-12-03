<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Modules\Fees\Calculation\Input\InstalmentFacts;
use Carbon\CarbonImmutable;

/**
 * The days a charge of an instalment made on $asOf is issued and due (design 3.7, D53, rulings C5b R-a and R-c).
 * Issued on the day it is made, $asOf: a charge is never backdated into an earlier month, nor dated after the day
 * it is made (made on time, that day is the row's own issue day). Due on the row's due day; when made after the
 * row's own issue day, on the later of that and $asOf plus the late-issue days, so a charge is never overdue on
 * the day it is made. Whether the books take $asOf is GenerateDues' question, not this one's.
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
    public static function for(InstalmentFacts $instalment, CarbonImmutable $asOf, int $lateIssueDueDays): self
    {
        $late = $asOf->greaterThan($instalment->issueOn);

        return new self($asOf, $late ? max($instalment->dueOn, $asOf->addDays($lateIssueDueDays)) : $instalment->dueOn);
    }
}
