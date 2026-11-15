<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation\Input;

use App\Modules\Fees\Calculation\CalendarDay;
use Carbon\CarbonImmutable;

/**
 * A charge that already exists (fee_charges), as far as generation cares: its head and the months it covers (none
 * for a charge with no months). The caller passes every charge of the enrolment, and every admission charge of the
 * student, whatever their source; a cancelled or written-off charge still counts, since its row and months stay
 * (design 3.6), so those months are never issued again.
 */
final readonly class ExistingCharge
{
    public string $headId;

    public ?CarbonImmutable $coversFrom;

    public ?CarbonImmutable $coversTo;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why). Dates are kept as
    // calendar days (CalendarDay), so the calculation compares days, never instants.
    public function __construct(string $headId, ?CarbonImmutable $coversFrom, ?CarbonImmutable $coversTo)
    {
        $this->headId = $headId;
        $this->coversFrom = CalendarDay::orNull($coversFrom);
        $this->coversTo = CalendarDay::orNull($coversTo);
    }
}
