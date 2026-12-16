<?php

declare(strict_types=1);

use App\Modules\Attendance\AttendancePermission as P;
use App\Modules\Attendance\AttendanceServiceProvider;
use App\Modules\Attendance\AttendanceSetting as S;

// Attendance (Stage 2 part 1): the roll call and period attendance taken in the facilitator app, their reports, the
// month's close and a parent's leave for a child. A feature module with no switch, so always on and never on the
// school admin's module switch (S19, S46). The plan registers every permission, setting and notification type up
// front (task A3), so later tasks add only screens and text.
return [
    'key' => 'attendance',
    'tier' => 'feature',
    'dependsOn' => ['school', 'people', 'leave'],
    'permissions' => [
        P::SYNC => 'permission.'.P::SYNC,
        P::ROLL_CALL_TAKE => 'permission.'.P::ROLL_CALL_TAKE,
        P::ROLL_CALL_ANY => 'permission.'.P::ROLL_CALL_ANY,
        P::PERIOD_TAKE => 'permission.'.P::PERIOD_TAKE,
        P::REPORTS_VIEW => 'permission.'.P::REPORTS_VIEW,
        P::REPORTS_VIEW_OWN => 'permission.'.P::REPORTS_VIEW_OWN,
        P::REPORTS_VIEW_ALL => 'permission.'.P::REPORTS_VIEW_ALL,
        P::REPORTS_VIEW_CHILD => 'permission.'.P::REPORTS_VIEW_CHILD,
        P::REPORTS_VIEW_SELF => 'permission.'.P::REPORTS_VIEW_SELF,
        P::MONTH_FINALISE => 'permission.'.P::MONTH_FINALISE,
        P::REVIEW_DECIDE => 'permission.'.P::REVIEW_DECIDE,
        P::SETTINGS_MANAGE => 'permission.'.P::SETTINGS_MANAGE,
        P::CHILD_LEAVE_REQUEST => 'permission.'.P::CHILD_LEAVE_REQUEST,
        P::CHILD_LEAVE_DECIDE => 'permission.'.P::CHILD_LEAVE_DECIDE,
    ],
    'roleGrants' => [
        // Accountant, librarian and support: none (the plan's table, S43; support ruling S79). REPORTS_VIEW_OWN opens
        // the section reports to staff; the principal and the school admin hold it with REPORTS_VIEW_ALL, which widens
        // what they see to every section (S203).
        'facilitator' => [P::SYNC, P::ROLL_CALL_TAKE, P::PERIOD_TAKE, P::REPORTS_VIEW, P::REPORTS_VIEW_OWN, P::CHILD_LEAVE_DECIDE],
        'principal' => [
            P::SYNC, P::ROLL_CALL_TAKE, P::ROLL_CALL_ANY, P::PERIOD_TAKE, P::REPORTS_VIEW, P::REPORTS_VIEW_OWN, P::REPORTS_VIEW_ALL,
            P::MONTH_FINALISE, P::REVIEW_DECIDE, P::SETTINGS_MANAGE, P::CHILD_LEAVE_DECIDE,
        ],
        'school_admin' => [P::ROLL_CALL_ANY, P::REPORTS_VIEW, P::REPORTS_VIEW_OWN, P::REPORTS_VIEW_ALL, P::REVIEW_DECIDE, P::SETTINGS_MANAGE],
        'parent' => [P::REPORTS_VIEW, P::REPORTS_VIEW_CHILD, P::CHILD_LEAVE_REQUEST],
        'student' => [P::REPORTS_VIEW, P::REPORTS_VIEW_SELF],
    ],
    'nav' => [
        ['group' => 'attendance', 'route' => 'attendance.reports', 'labelKey' => 'attendance.nav.reports', 'icon' => 'list', 'permission' => P::REPORTS_VIEW_OWN],
        ['group' => 'attendance', 'route' => 'attendance.review', 'labelKey' => 'attendance.nav.review', 'icon' => 'list', 'permission' => P::REVIEW_DECIDE],
        ['group' => 'attendance', 'route' => 'attendance.finalise', 'labelKey' => 'attendance.nav.finalise', 'icon' => 'list', 'permission' => P::MONTH_FINALISE],
        ['group' => 'attendance', 'route' => 'attendance.settings', 'labelKey' => 'attendance.nav.settings', 'icon' => 'settings', 'permission' => P::SETTINGS_MANAGE],
    ],
    'settings' => [
        // Whether facilitators take attendance each period as well as the roll call.
        S::PERIOD_ATTENDANCE => ['type' => 'bool', 'default' => true, 'permission' => P::SETTINGS_MANAGE],
        // How many school days back a mark still changes without the office's review (ConflictRule::mustHold).
        S::REVIEW_WINDOW => ['type' => 'int', 'default' => 7, 'rules' => ['integer', 'between:1,60'], 'permission' => P::SETTINGS_MANAGE],
        // Within how many hours of roll call the family hears of an absence.
        S::ALERT_WITHIN_HOURS => ['type' => 'int', 'default' => 4, 'rules' => ['integer', 'between:1,12'], 'permission' => P::SETTINGS_MANAGE],
    ],
    'notifications' => [
        // To the linked guardians and the student with a login.
        'attendance.absent' => ['channels' => ['inbox', 'push', 'email']],
        'attendance.present_after_all' => ['channels' => ['inbox', 'push', 'email']],
        // To the roll-call taker.
        'attendance.child_leave_asked' => ['channels' => ['inbox', 'push']],
        // To the guardians and the student with a login.
        'attendance.child_leave_answered' => ['channels' => ['inbox', 'push', 'email']],
    ],
    'provider' => AttendanceServiceProvider::class,
];
