<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\PeriodStatus;
use App\Modules\Ledger\Queries\PeriodQueries;
use Carbon\CarbonImmutable;

/** Periods over the current school's fiscal_periods and fiscal_years. */
final readonly class LedgerPeriods implements Periods
{
    public function isOpen(CarbonImmutable $date): bool
    {
        return PeriodQueries::periodOn($date)?->status === PeriodStatus::Open;
    }

    public function earliestOpenDate(?CarbonImmutable $onOrAfter = null): ?CarbonImmutable
    {
        $first = PeriodQueries::earliestOpen($onOrAfter)?->starts_on;

        return $first === null || $onOrAfter === null ? $first : max($first, CarbonImmutable::parse($onOrAfter->toDateString()));
    }

    public function fiscalYearName(CarbonImmutable $date): string
    {
        return PeriodQueries::yearOn($date)->name ?? throw PeriodLock::closed();
    }

    public function lockOpen(CarbonImmutable $date): string
    {
        return PeriodLock::open($date, 'Periods::lockOpen()')->fiscalYear->name;
    }
}
