<?php

declare(strict_types=1);

namespace App\Modules\Leave;

/**
 * What a staff member's day row says (T1, T32): there (checked in, or marked present by the office), on leave (an
 * approved request's mark, or the office's), or absent (the office's mark only). A school day with no row is "not
 * marked", which is never stored (StaffDayStatuses decides it).
 */
enum StaffDayStatus: string
{
    case Present = 'present';
    case Absent = 'absent';
    case Leave = 'leave';
}
