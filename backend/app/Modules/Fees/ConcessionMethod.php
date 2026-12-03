<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * How a concession reduces a charge (design 3.5, D11): `percent`, a share of the charge (its `rate`, from 0 to 1);
 * `fixed_per_month`, an amount for each month the charge covers within the concession's months (its `amount`),
 * capped at the charge. Calculation\ConcessionAmount works it out.
 */
enum ConcessionMethod: string
{
    case Percent = 'percent';
    case FixedPerMonth = 'fixed_per_month';
}
