<?php

declare(strict_types=1);

namespace App\Modules\Attendance;

/** The Attendance setting keys (module.php declares them, their types and defaults). */
final class AttendanceSetting
{
    /** Whether facilitators take attendance each period as well as the roll call. */
    public const string PERIOD_ATTENDANCE = 'attendance.period_attendance';

    /** How many school days back a mark changes without the office's review (ConflictRule::mustHold). */
    public const string REVIEW_WINDOW = 'attendance.review_window_school_days';

    /** Within how many hours of roll call the family hears of an absence. */
    public const string ALERT_WITHIN_HOURS = 'attendance.alert_within_hours';
}
