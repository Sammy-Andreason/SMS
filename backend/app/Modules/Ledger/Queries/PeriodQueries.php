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

    /** The earliest open month. */
    /** The earliest open month, or the earliest that ends on or after $onOrAfter. */
    public static function earliestOpen(?CarbonImmutable $onOrAfter = null): ?FiscalPeriod
    {
        return FiscalPeriod::query()->where('status', PeriodStatus::Open)
            ->when($onOrAfter !== null, fn (Builder $query) => $query->where('ends_on', '>=', $onOrAfter?->toDateString()))
            ->orderBy('starts_on')->first();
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
