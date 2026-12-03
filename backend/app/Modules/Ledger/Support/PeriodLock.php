<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\PostingRefused;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\PeriodStatus;
use App\Modules\Ledger\Queries\PeriodQueries;
use App\Platform\Database\Transactions;
use Carbon\CarbonImmutable;

/**
 * The one share lock on a month (design 5.5, step 7), inside the ledger: the Poster takes it before it numbers a
 * journal, and Periods::lockOpen before an Action numbers its own document.
 */
final class PeriodLock
{
    /**
     * The open month of $date, with its year, held FOR SHARE until the transaction ends. Throws NotInTransaction
     * (naming $caller) outside one, and refuses (`entry_date`, `ledger.period_closed`) a month closed or missing (a missing one marked `noMonth`).
     */
    public static function open(CarbonImmutable $date, string $caller): FiscalPeriod
    {
        Transactions::requireTransaction($caller);

        $period = PeriodQueries::periodOn($date, lock: true);

        if ($period === null) {
            throw self::missing();
        }

        return $period->status === PeriodStatus::Open ? $period : throw self::closed();
    }

    public static function closed(): PostingRefused
    {
        return new PostingRefused('ledger.period_closed', 'entry_date');
    }

    /** The same refusal for a date in no month of the books, marked so (PostingRefused::$noMonth). */
    public static function missing(): PostingRefused
    {
        return new PostingRefused('ledger.period_closed', 'entry_date', noMonth: true);
    }
}
