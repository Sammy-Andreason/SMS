<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Models\FiscalYear;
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

    public function earliestOpenDate(): ?CarbonImmutable
    {
        return PeriodQueries::earliestOpen()?->starts_on;
    }

    public function fiscalYearName(CarbonImmutable $date): string
    {
        return PeriodQueries::yearOn($date)->name ?? throw PeriodLock::missing();
    }

    public function fiscalYearRange(string $name): ?array
    {
        $year = FiscalYear::query()->where('name', $name)->first(['id', 'starts_on', 'ends_on']);

        return $year === null ? null : [$year->starts_on, $year->ends_on];
    }

    public function lockOpen(CarbonImmutable $date): string
    {
        return PeriodLock::open($date, 'Periods::lockOpen()')->fiscalYear->name;
    }
}
