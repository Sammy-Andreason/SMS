<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\PostingRefused;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\PeriodStatus;
use App\Modules\Ledger\Queries\PeriodQueries;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;

/** Periods over the current school's fiscal_periods and fiscal_years. */
final readonly class LedgerPeriods implements Periods
{
    public function __construct(private SchoolClock $clock) {}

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

    public function lockOpenOrToday(CarbonImmutable $date, bool $postToday, string $dateField, string $closedKey, string $missingKey): array
    {
        try {
            return [$date, $this->lockOpen($date)];
        } catch (PostingRefused $refused) {
            if ($refused->noMonth) {
                throw new PostingRefused($missingKey, $dateField);
            }
            if (! $postToday) {
                throw new PostingRefused($closedKey, $dateField);
            }
            $today = $this->today();

            try {
                return [$today, $this->lockOpen($today)];
            } catch (PostingRefused $closed) {
                throw $closed->noMonth ? new PostingRefused($missingKey, 'entry_date') : $closed;
            }
        }
    }

    public function lockReversalDay(CarbonImmutable $original): CarbonImmutable
    {
        $day = CarbonImmutable::parse($original->toDateString(), 'UTC');
        // A month already closed is not tried: today's is the only month locked. A caller locking several in the order of
        // its reversalDay() reads (VoidPayment) takes them in date order only while no month closes or reopens between
        // that read and these locks; otherwise today's month can be held before a later one. That is harmless: every
        // lock here is FOR SHARE, and a close or a reopen locks exactly one month row (PeriodTransition).
        if (! $this->isOpen($day)) {
            $this->lockOpen($this->today());

            return $this->today();
        }

        try {
            $this->lockOpen($day);

            return $day;
        } catch (PostingRefused $refused) {
            if ($refused->noMonth) {
                throw $refused;
            }
            $today = $this->today();
            $this->lockOpen($today);

            return $today;
        }
    }

    public function reversalDay(CarbonImmutable $original): CarbonImmutable
    {
        $day = CarbonImmutable::parse($original->toDateString(), 'UTC');

        return $this->isOpen($day) ? $day : $this->today();
    }

    /** The school's today as a calendar day. */
    private function today(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->clock->today()->toDateString(), 'UTC');
    }
}
