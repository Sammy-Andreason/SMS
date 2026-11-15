<?php

declare(strict_types=1);

namespace App\Modules\Ledger;

/** What a ledger_period_events row records: a month closed, or reopened (with a reason). */
enum PeriodAction: string
{
    case Closed = 'closed';
    case Reopened = 'reopened';
}
