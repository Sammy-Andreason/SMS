<?php

declare(strict_types=1);

use App\Modules\Leave\Approvals\LeaveRequestsQueue;
use App\Modules\Leave\LeavePermission as P;
use App\Modules\Leave\LeaveServiceProvider;
use App\Modules\Leave\Support\StaffTodayHomeCard;

// Leave (Stage 2 part 2): staff leave types and balances, leave requests and their decision, and the staff member's
// days (check-in and the office's marks, T1). A feature module with no switch, so always on and never on the school
// admin's module switch (T48). The plan registers every permission, setting and notification type up front (task P1),
// so later tasks add only screens and text.
return [
    'key' => 'leave',
    'tier' => 'feature',
    'dependsOn' => ['school', 'people'],
    'permissions' => [
        P::CHECK_IN => 'permission.'.P::CHECK_IN,
        P::ATTENDANCE_VIEW => 'permission.'.P::ATTENDANCE_VIEW,
        P::ATTENDANCE_MARK => 'permission.'.P::ATTENDANCE_MARK,
        P::REQUEST_CREATE => 'permission.'.P::REQUEST_CREATE,
        P::REQUEST_DECIDE => 'permission.'.P::REQUEST_DECIDE,
        P::TYPES_MANAGE => 'permission.'.P::TYPES_MANAGE,
        P::BALANCE_VIEW_ALL => 'permission.'.P::BALANCE_VIEW_ALL,
        P::BALANCE_ADJUST => 'permission.'.P::BALANCE_ADJUST,
    ],
    'roleGrants' => [
        // CHECK_IN and REQUEST_CREATE are also on every staff role, a custom one included (PermissionRegistry::
        // EVERY_STAFF_ROLE, T37); the built-in roles are named here too, since the registry's grants come from the
        // manifests (N10). Support acts for the office but is no member of staff: it sees, it does not check in.
        'school_admin' => [
            P::CHECK_IN, P::ATTENDANCE_VIEW, P::ATTENDANCE_MARK, P::REQUEST_CREATE, P::REQUEST_DECIDE, P::TYPES_MANAGE,
            P::BALANCE_VIEW_ALL, P::BALANCE_ADJUST,
        ],
        'principal' => [
            P::CHECK_IN, P::ATTENDANCE_VIEW, P::ATTENDANCE_MARK, P::REQUEST_CREATE, P::REQUEST_DECIDE, P::TYPES_MANAGE,
            P::BALANCE_VIEW_ALL,
        ],
        'accountant' => [P::CHECK_IN, P::REQUEST_CREATE],
        'facilitator' => [P::CHECK_IN, P::REQUEST_CREATE],
        'librarian' => [P::CHECK_IN, P::REQUEST_CREATE],
        // Not the balances (owner decision D38, fix round): a balance per type tells who took maternity or medical
        // leave, as the board's leave type would. So support has no balance screens, and no Grant now on them.
        'support' => [P::ATTENDANCE_VIEW, P::TYPES_MANAGE],
    ],
    'nav' => [
        // The leave requests waiting for a decision, and those decided (L5).
        ['group' => 'home', 'route' => 'leave.approvals', 'labelKey' => 'leave.nav.requests', 'icon' => 'list', 'permission' => P::REQUEST_DECIDE, 'active' => ['leave.approvals', 'leave.requests.*']],
        // The leave types and the leave year (L1). The starting types are seeded when this screen first opens, never
        // when a school is created (T50).
        // Every staff member's leave balances (L2), shown after People's Staff (ruling T173).
        ['group' => 'school', 'after' => 'people.staff', 'route' => 'leave.balances', 'labelKey' => 'leave.nav.balances', 'icon' => 'users', 'permission' => P::BALANCE_VIEW_ALL, 'active' => ['leave.balances', 'leave.staff']],
        // The staff board on a day and the office's marks (D1), after Staff too, so after the leave balances (manifest
        // order) where shown, and right after Staff for support, who has no balances (ruling L16, review N2).
        ['group' => 'school', 'after' => 'people.staff', 'route' => 'leave.staff_attendance', 'labelKey' => 'leave.nav.staff_attendance', 'icon' => 'users', 'permission' => P::ATTENDANCE_VIEW],
        ['group' => 'settings', 'route' => 'leave.types', 'labelKey' => 'leave.nav.types', 'icon' => 'list', 'permission' => P::TYPES_MANAGE, 'active' => ['leave.types', 'leave.types.*']],
    ],
    // The approvals inbox counts the leave requests waiting for the signed-in user's decision (L5, N11).
    'approvals' => [LeaveRequestsQueue::class],
    // "Staff today" on the school home: present, on leave, absent and not marked yet (D1).
    'homeCards' => [StaffTodayHomeCard::class],
    'settings' => [
        // The month the leave year starts on the first of (T17). Changed only through SaveLeaveYearStart (L1), which
        // refuses once a year is opened.
        'leave.year_start_month' => ['type' => 'int', 'default' => 1, 'rules' => ['integer', 'between:1,12'], 'permission' => P::TYPES_MANAGE],
    ],
    'notifications' => [
        // To every decider but the requester (LeaveDeciders, L4).
        'leave.request_submitted' => ['channels' => ['inbox', 'push']],
        // To the staff member who asked.
        'leave.request_decided' => ['channels' => ['inbox', 'push', 'email']],
    ],
    'provider' => LeaveServiceProvider::class,
];
