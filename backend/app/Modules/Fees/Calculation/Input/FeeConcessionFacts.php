<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation\Input;

use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\ConcessionMethod;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * An approved concession of the fee enrolment (fee_concessions, design 3.5, D11), as generation reads it: its head,
 * a percent of each charge ($rate, from 0 to 1, as numeric(9,6) gives it) or a fixed amount per month ($amount),
 * from the first of month $fromMonth to the first of month $toMonth (included), or with no end. The caller passes
 * only concessions approved (an ended one too, for the months it was in force), in a fixed order.
 */
final readonly class FeeConcessionFacts
{
    public string $id;

    public string $headId;

    public ConcessionMethod $method;

    public ?string $rate;

    public ?Money $amount;

    public CarbonImmutable $fromMonth;

    public ?CarbonImmutable $toMonth;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why). Dates are kept as
    // calendar days (CalendarDay), so the calculation compares days, never instants.
    public function __construct(string $id, string $headId, ConcessionMethod $method, ?string $rate, ?Money $amount, CarbonImmutable $fromMonth, ?CarbonImmutable $toMonth)
    {
        $this->id = $id;
        $this->headId = $headId;
        $this->method = $method;
        $this->rate = $rate;
        $this->amount = $amount;
        $this->fromMonth = CalendarDay::of($fromMonth);
        $this->toMonth = CalendarDay::orNull($toMonth);
    }
}
