<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use Carbon\CarbonImmutable;

/**
 * A run of whole, consecutive months (design 3.4): from the first of $first to the last day of $last, $months long.
 * A charge covers one run, so the database's no-overlap rule sees exactly the months it charges.
 */
final readonly class MonthRange
{
    public CarbonImmutable $first;

    public CarbonImmutable $last;

    public int $months;

    // Not promoted: the assignments are statements the coverage sees (PricedLine says why).
    private function __construct(CarbonImmutable $first, CarbonImmutable $last, int $months)
    {
        $this->first = $first;
        $this->last = $last;
        $this->months = $months;
    }

    /**
     * The firsts of the months from $from's month to $to's, both included; none when $to's month is before $from's.
     *
     * @return list<CarbonImmutable>
     */
    public static function monthsBetween(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $months = [];
        for ($month = $from->startOfMonth(); ! $month->greaterThan($to); $month = $month->addMonth()) {
            $months[] = $month;
        }

        return $months;
    }

    /**
     * Of $months (a charge's, firsts of month, in order), the ones an adjustment took: from $from to $to (its last
     * month; null: the charge's last), both included; all of them when $from is null (C12 simplify #6: the one rule
     * for leaver settlement, the months away and a price correction).
     *
     * @param  list<CarbonImmutable>  $months
     * @return list<CarbonImmutable>
     */
    public static function taken(array $months, ?CarbonImmutable $from, ?CarbonImmutable $to = null): array
    {
        return array_values(array_filter($months, fn (CarbonImmutable $month): bool => ($from === null || ! $month->lessThan($from)) && ($to === null || ! $month->greaterThan($to))));
    }

    /**
     * $months (firsts of month, in order; the keys do not matter) as the runs of consecutive months they make. With
     * $alike (each month's value, keyed by its Y-m-d), a run also ends where a month's value differs from the month
     * before's (phase C review I2: where the price or the plan's rate in force changes).
     *
     * @param  array<int, CarbonImmutable>  $months
     * @param  array<string, string>  $alike
     * @return list<self>
     */
    public static function runs(array $months, array $alike = []): array
    {
        $runs = [];
        $open = null;
        $openKey = null;

        foreach ($months as $month) {
            $key = $alike[$month->toDateString()] ?? '';
            if ($open !== null && $open->last->addMonth()->equalTo($month) && $key === $openKey) {
                $open = new self($open->first, $month, $open->months + 1);

                continue;
            }
            if ($open !== null) {
                $runs[] = $open;
            }
            $open = new self($month, $month, 1);
            $openKey = $key;
        }

        if ($open !== null) {
            $runs[] = $open;
        }

        return $runs;
    }

    /** The run from month $first to month $last (firsts of month, $last not before $first), both included. */
    public static function spanning(CarbonImmutable $first, CarbonImmutable $last): self
    {
        return new self($first, $last, count(self::monthsBetween($first, $last)));
    }

    /** The last day of the run's last month. */
    public function coversTo(): CarbonImmutable
    {
        return $this->last->endOfMonth()->startOfDay();
    }
}
