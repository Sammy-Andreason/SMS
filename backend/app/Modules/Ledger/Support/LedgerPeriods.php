<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\PostingRefused;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\PeriodStatus;
use App\Modules\Ledger\Queries\PeriodQueries;
use App\Platform\Database\NotInTransaction;
use App\Platform\Database\Transactions;
use Carbon\CarbonImmutable;

/** Periods over the current school's fiscal_periods and fiscal_years. */
final readonly class LedgerPeriods implements Periods
{
    public function isOpen(CarbonImmutable $date): bool
    {
        return PeriodQueries::periodOn($date)?->status === PeriodStatus::Open;
    }

    public function earliestOpenDate(): ?CarbonImmutable
    {
        return PeriodQueries::earliestOpen()?->starts_on;
    }

    public function fiscalYearName(CarbonImmutable $date): string
    {
        return PeriodQueries::yearOn($date)->name ?? throw self::closed();
    }

    public function lockOpen(CarbonImmutable $date): string
    {
        return $this->lockOpenPeriod($date, 'Periods::lockOpen()')->fiscalYear()->firstOrFail()->name;
    }

    /**
     * The open month of $date, held FOR SHARE until the transaction ends (design 5.5, step 7): the lock the Poster
     * takes before it numbers a journal, and lockOpen() before an Action numbers its document. $caller names the
     * call in the NotInTransaction message.
     */
    public function lockOpenPeriod(CarbonImmutable $date, string $caller): FiscalPeriod
    {
        if (! Transactions::inTransaction()) {
            throw NotInTransaction::make($caller);
        }

        $period = PeriodQueries::periodOn($date, lock: true);

        return $period?->status === PeriodStatus::Open ? $period : throw self::closed();
    }

    private static function closed(): PostingRefused
    {
        return new PostingRefused('ledger.period_closed', 'entry_date');
    }
}
