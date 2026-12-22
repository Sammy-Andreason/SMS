<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * How a student pays the plan heads over the year (design 3.3, D2): twelve monthly instalments, four quarterly
 * (pilot plan F1.1), two half-yearly or one annual. The cases read shortest instalment first (R40), the order every
 * list of plans shows. The instalments and the months each covers are the fee calendar's rows (C3), not this enum's.
 */
enum FeePlan: string
{
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case HalfYearly = 'half_yearly';
    case Annual = 'annual';
}
