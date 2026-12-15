<?php

declare(strict_types=1);

namespace App\Modules\Leave;

/** How a leave type's days are counted (T23): school days only, or every day from the first to the last. */
enum LeaveCounting: string
{
    case SchoolDays = 'school_days';
    case CalendarDays = 'calendar_days';
}
