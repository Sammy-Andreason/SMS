<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * How a student pays the plan heads over the year (design 3.3, D2): twelve monthly instalments, two half-yearly
 * or one annual. The instalments and the months each covers are the fee calendar's rows (C3), not this enum's.
 */
enum FeePlan: string
{
    case Monthly = 'monthly';
    case HalfYearly = 'half_yearly';
    case Annual = 'annual';
}
