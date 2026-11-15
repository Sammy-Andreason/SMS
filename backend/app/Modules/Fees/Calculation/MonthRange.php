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
     * $months (firsts of month, in order; the keys do not matter) as the runs of consecutive months they make.
     *
     * @param  array<int, CarbonImmutable>  $months
     * @return list<self>
     */
    public static function runs(array $months): array
    {
        $runs = [];

        foreach ($months as $month) {
            $open = array_pop($runs);
            if ($open !== null && $open->last->addMonth()->equalTo($month)) {
                $runs[] = new self($open->first, $month, $open->months + 1);
            } else {
                if ($open !== null) {
                    $runs[] = $open;
                }
                $runs[] = new self($month, $month, 1);
            }
        }

        return $runs;
    }

    /** The last day of the run's last month. */
    public function coversTo(): CarbonImmutable
    {
        return $this->last->endOfMonth()->startOfDay();
    }
}
