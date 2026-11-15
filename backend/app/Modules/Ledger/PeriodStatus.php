<?php

declare(strict_types=1);

namespace App\Modules\Ledger;

/** A month of the books (design 3.12): open for posting, or closed by ClosePeriod until ReopenPeriod. */
enum PeriodStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
}
