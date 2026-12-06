<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * One account's movement day by day from a day on (AccountTotals::dailyMovements(); plan E4, M7): its balance at the end
 * of the day before `$from`, and its net movement on each day with lines from `$from` on (normal-side signed, as
 * AccountTotals::net(), ascending by day; a day with no lines is not listed). What a balance was at the end of any of
 * those days follows: the petty cash float a voucher may not take below nothing on any day, and its running balance.
 */
final readonly class DailyMovements
{
    /**
     * @param  array<string, Money>  $days  `YYYY-MM-DD` => net movement that day, ascending
     */
    public function __construct(public CarbonImmutable $from, public Money $before, public array $days) {}

    /** The balance at the end of the last day read: the balance before plus every day's movement. */
    public function closing(): Money
    {
        return Money::sum([$this->before, ...array_values($this->days)]);
    }

    /**
     * The lowest balance at the end of any day from `$from` on (`$from` itself included, with or without lines; a day
     * between two listed days holds the earlier one's end).
     */
    public function lowest(): Money
    {
        $running = $this->before;
        $lowest = isset($this->days[$this->from->toDateString()]) ? null : $this->before;
        foreach ($this->days as $net) {
            $running = $running->plus($net);
            $lowest = $lowest === null || $running->compare($lowest) < 0 ? $running : $lowest;
        }

        return $lowest ?? $running;
    }
}
