<?php

declare(strict_types=1);

namespace App\Modules\Leave\Support;

use App\Modules\Leave\LeaveCounting;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\People\Models\Staff;
use Carbon\CarbonImmutable;

/** Leave days, always a multiple of 0.5: a part year's grant (T20) and the days a request takes (T23). */
final class LeaveDays
{
    /**
     * $yearlyDays for $monthsLeft of twelve months, to the nearest half day, a quarter rounding up (T20). Exact: a
     * true half is (6k + 3) / 6, which floating point divides exactly.
     */
    public static function proRata(float $yearlyDays, int $monthsLeft): float
    {
        return round($yearlyDays * $monthsLeft / 12 * 2) / 2;
    }

    /**
     * The days from $first to $last, both included, as $type counts them for $staff: 0.5 for a half day (the caller
     * has checked it is a single working day of theirs); their working days for a type that counts them (`school_days`
     * in storage, "Working days" on screens: a break's weekdays count for someone who works during student breaks,
     * design 2026-12-18); every day for a calendar-day type.
     */
    public static function count(LeaveType $type, CarbonImmutable $first, CarbonImmutable $last, bool $halfDay, WorkingDays $working, Staff $staff): float
    {
        if ($halfDay) {
            return 0.5;
        }

        return match ($type->counting) {
            // A whole number of days either way, returned as a float.
            LeaveCounting::SchoolDays => $working->count($staff, $first, $last),
            LeaveCounting::CalendarDays => $first->startOfDay()->diffInDays($last->startOfDay()) + 1,
        };
    }

    /** $days as a plain number with no trailing ".0": "10", "2.5", "-1", and "0" (never "-0"). */
    public static function number(float $days): string
    {
        return (string) ($days + 0.0);
    }

    /** The days from $from to $to as the app shows them (prototype fmtRange): "Mon 15 Mar", "Mon 15 Mar to Wed 17 Mar". */
    public static function range(CarbonImmutable $from, CarbonImmutable $to): string
    {
        $first = $from->format('D j M');

        // `(string)` here and in label() is for the type checker: the text reads the same without it (mutants ignored).
        return $from->isSameDay($to) ? $first : (string) __('leave.request.range', ['from' => $first, 'to' => $to->format('D j M')]); // @pest-mutate-ignore: RemoveStringCast
    }

    /** $days in words, with no trailing ".0": "half a day", "1 day", "2.5 days" (prototype fmtDays). */
    public static function label(float $days): string
    {
        return match ($days) {
            0.5 => __('leave.days.half'),
            1.0 => __('leave.days.one'),
            default => __('leave.days.many', ['days' => (string) $days]), // @pest-mutate-ignore: RemoveStringCast
        };
    }
}
