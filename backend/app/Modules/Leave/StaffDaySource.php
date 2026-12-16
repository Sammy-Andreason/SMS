<?php

declare(strict_types=1);

namespace App\Modules\Leave;

/**
 * Who wrote a staff member's day row: the person checking in from the app (always present, with the time), the office
 * marking it on the website, or the approval of a leave request covering that day (T33).
 */
enum StaffDaySource: string
{
    case CheckIn = 'check_in';
    case Office = 'office';
    case LeaveApproval = 'leave_approval';
}
