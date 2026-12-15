<?php

declare(strict_types=1);

namespace App\Modules\Leave;

/** The Leave permissions (module.php registers them and their default grants, plan P1, T36). */
final class LeavePermission
{
    /** Checking in for the day from the app. Held by every staff role, a custom one included, never a tick (T37). */
    public const string CHECK_IN = 'staff.attendance.check_in';

    /** Seeing every staff member's days. */
    public const string ATTENDANCE_VIEW = 'staff.attendance.view';

    /** Marking a staff member's day from the office. */
    public const string ATTENDANCE_MARK = 'staff.attendance.mark';

    /** Asking for leave for oneself. Held by every staff role, a custom one included, never a tick (T37). */
    public const string REQUEST_CREATE = 'leave.request.create';

    /** Approving or rejecting another staff member's leave. */
    public const string REQUEST_DECIDE = 'leave.request.decide';

    /** The leave types, their yearly policies and the month the leave year starts. */
    public const string TYPES_MANAGE = 'leave.types.manage';

    /** Seeing every staff member's leave balances. */
    public const string BALANCE_VIEW_ALL = 'leave.balance.view_all';

    /** Adding or taking away leave days by hand, with a note. */
    public const string BALANCE_ADJUST = 'leave.balance.adjust';
}
