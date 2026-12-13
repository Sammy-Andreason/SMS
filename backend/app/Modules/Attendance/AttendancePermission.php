<?php

declare(strict_types=1);

namespace App\Modules\Attendance;

/** The Attendance permissions (module.php registers them and their default grants, plan S43). */
final class AttendancePermission
{
    /** The app's sync routes; each event is then checked against ROLL_CALL_TAKE or PERIOD_TAKE. */
    public const string SYNC = 'attendance.sync';

    /** Taking the roll call of the sections the caller is the roll-call taker of. */
    public const string ROLL_CALL_TAKE = 'attendance.roll_call.take';

    /** Taking or correcting the roll call of any section. */
    public const string ROLL_CALL_ANY = 'attendance.roll_call.any';

    /** Taking period attendance. */
    public const string PERIOD_TAKE = 'attendance.period.take';

    /** The report routes; what the caller sees comes from the four VIEW_ scopes below. */
    public const string REPORTS_VIEW = 'attendance.reports.view';

    /** Reports of the caller's own sections. */
    public const string REPORTS_VIEW_OWN = 'attendance.reports.view_own';

    /** Reports of every section. */
    public const string REPORTS_VIEW_ALL = 'attendance.reports.view_all';

    /** A parent's view of their own children (never offered on a staff role). */
    public const string REPORTS_VIEW_CHILD = 'attendance.reports.view_child';

    /** A student's view of their own attendance (never offered on a staff role). */
    public const string REPORTS_VIEW_SELF = 'attendance.reports.view_self';

    /** Finalising a month's attendance. */
    public const string MONTH_FINALISE = 'attendance.month.finalise';

    /** Deciding a held event in the review queue. */
    public const string REVIEW_DECIDE = 'attendance.review.decide';

    /** The attendance settings. */
    public const string SETTINGS_MANAGE = 'attendance.settings.manage';

    /** A parent asking leave for a child (never offered on a staff role). */
    public const string CHILD_LEAVE_REQUEST = 'child_leave.request';

    /** Accepting or declining a child's leave. */
    public const string CHILD_LEAVE_DECIDE = 'child_leave.decide';
}
