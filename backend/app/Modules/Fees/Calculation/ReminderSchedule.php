<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use Carbon\CarbonImmutable;

/**
 * Which overdue reminder step a student is owed today (design 9.2, D30), pure. The steps fall $days after the oldest
 * overdue charge's due day (the school's `fees.reminders.days`; 3, 10 and 20 by default), numbered from 1, then one
 * more every $repeat days after the last (`fees.reminders.repeat_days`, 30). Only the latest step reached is owed:
 * steps missed (reminders off, the cap) are not sent one a day afterwards.
 *
 * A step is taken once: it is owed only while the last reminder that took a step for this due day ($lastTaken) is
 * before the step's own day. Keyed on that day, not on the step's number, so a change of the school's days does not
 * make the steps already taken mean others (review M4). And no step goes within $minGap days of the last SMS sent to
 * the family for any charge ($lastSent; ReminderSettings::MIN_GAP_DAYS, review M3): it waits, and goes once the gap
 * allows. Days are calendar days (CalendarDay).
 *
 * $days are ascending and above nothing, and $repeat is above nothing (Support\ReminderSettings checks both).
 */
final class ReminderSchedule
{
    /**
     * @param  list<int>  $days
     */
    public static function stepDue(CarbonImmutable $oldestDueOn, CarbonImmutable $today, array $days, int $repeat, ?CarbonImmutable $lastTaken, ?CarbonImmutable $lastSent = null, int $minGap = 0): ?int
    {
        $due = CalendarDay::of($oldestDueOn);
        $day = CalendarDay::of($today);
        // Both are midnight UTC, so the difference is whole days.
        $elapsed = (int) $due->diffInDays($day);
        $step = count(array_filter($days, fn (int $offset): bool => $offset <= $elapsed));

        if ($step === 0) {
            return null;
        }

        $offset = $days[$step - 1];
        if ($step === count($days)) {
            $repeats = intdiv($elapsed - $offset, $repeat);
            $step += $repeats;
            $offset += $repeats * $repeat;
        }

        $taken = $lastTaken !== null && ! CalendarDay::of($lastTaken)->lessThan($due->addDays($offset));
        $tooSoon = $lastSent !== null && $day->lessThan(CalendarDay::of($lastSent)->addDays($minGap));

        return $taken || $tooSoon ? null : $step;
    }
}
