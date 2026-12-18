<?php

declare(strict_types=1);

namespace App\Modules\Leave;

/**
 * How a leave type's days are counted (T23): the person's working days only, or every day from the first to the last.
 * `school_days` is the stored value from before staff had working days of their own (design 2026-12-18); screens say
 * "Working days".
 */
enum LeaveCounting: string
{
    case SchoolDays = 'school_days';
    case CalendarDays = 'calendar_days';
}
