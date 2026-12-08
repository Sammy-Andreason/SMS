<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries;

use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\PeriodStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/** The current school's months and years, by date. */
final class PeriodQueries
{
    /**
     * The month $date lies in, with its year, if the books have one; held FOR SHARE until the transaction ends when
     * $lock (the period row only: the year is read after, unlocked).
     */
    public static function periodOn(CarbonImmutable $date, bool $lock = false): ?FiscalPeriod
    {
        return self::covering(FiscalPeriod::query()->with('fiscalYear'), $date)->when($lock, fn (Builder $query) => $query->sharedLock())->first();
    }

    /** The financial year $date lies in, if any. */
    public static function yearOn(CarbonImmutable $date): ?FiscalYear
    {
        return self::covering(FiscalYear::query(), $date)->first();
    }

    /**
     * The months before $period from the first day $from on (every earlier one with none), held FOR SHARE until the
     * transaction ends, in date order (ClosePeriod: a reopen of the month before, which takes it FOR UPDATE, then
     * commits wholly before the close reads it or waits for the close).
     */
    public static function lockEarlier(FiscalPeriod $period, ?string $from): void
    {
        FiscalPeriod::query()->where('starts_on', '<', $period->starts_on->toDateString())
            ->when($from !== null, fn (Builder $query) => $query->where('starts_on', '>=', $from))
            ->orderBy('starts_on')->sharedLock()->pluck('id');
    }

    /** Whether a month after $period is closed (ReopenPeriod: only the latest closed month reopens). */
    public static function laterClosed(FiscalPeriod $period): bool
    {
        return FiscalPeriod::query()->where('status', PeriodStatus::Closed)->where('starts_on', '>', $period->starts_on->toDateString())->exists();
    }

    /** The latest closed month, if any. */
    public static function latestClosed(): ?FiscalPeriod
    {
        return FiscalPeriod::query()->where('status', PeriodStatus::Closed)->orderByDesc('starts_on')->first();
    }

    /** The earliest open month. */
    public static function earliestOpen(): ?FiscalPeriod
    {
        return FiscalPeriod::query()->where('status', PeriodStatus::Open)->orderBy('starts_on')->first();
    }

    /**
     * @template TModel of FiscalPeriod|FiscalYear
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private static function covering(Builder $query, CarbonImmutable $date): Builder
    {
        return $query->where('starts_on', '<=', $date->toDateString())->where('ends_on', '>=', $date->toDateString());
    }
}
