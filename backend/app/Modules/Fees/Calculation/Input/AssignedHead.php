<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation\Input;

use Carbon\CarbonImmutable;

/**
 * A selected head assigned to the fee enrolment (fee_enrolment_heads, D9): from the first of month $from to the
 * first of month $to, both included, or with no end.
 */
final readonly class AssignedHead
{
    public string $headId;

    public CarbonImmutable $from;

    public ?CarbonImmutable $to;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why).
    public function __construct(string $headId, CarbonImmutable $from, ?CarbonImmutable $to)
    {
        $this->headId = $headId;
        $this->from = $from;
        $this->to = $to;
    }
}
