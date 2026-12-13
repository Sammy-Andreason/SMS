<?php

declare(strict_types=1);

use App\Modules\School\SchoolServiceProvider;
use App\Modules\School\Weekday;

$manage = ['school.year.manage', 'school.class.manage', 'school.subject.manage', 'school.structure.view', 'school.calendar.manage', 'school.calendar.view'];

return [
    'key' => 'school',
    'tier' => 'core',
    'dependsOn' => [],
    'permissions' => [
        'school.year.manage' => 'permission.school.year.manage',
        'school.class.manage' => 'permission.school.class.manage',
        'school.subject.manage' => 'permission.school.subject.manage',
        'school.structure.view' => 'permission.school.structure.view',
        // Owner decision O11: reopening a closed year is the school admin's alone (not support's).
        'school.year.reopen' => 'permission.school.year.reopen',
        // Owner decision O18: changing or voiding a closed year's sections is the school admin's alone too.
        'school.section.edit_closed' => 'permission.school.section.edit_closed',
        // The facilitator app's own sections (Stage 1: the app reads, the school web manages).
        'app.sections.view' => 'permission.app.sections.view',
        // The school calendar (Stage 2 part 1, A2): weekdays and closures, set on the web; every role reads it.
        'school.calendar.manage' => 'permission.school.calendar.manage',
        'school.calendar.view' => 'permission.school.calendar.view',
    ],
    'roleGrants' => [
        'school_admin' => [...$manage, 'school.year.reopen', 'school.section.edit_closed'],
        // Support acts for the school admin, except granting support access itself (a Platform permission).
        'support' => $manage,
        'principal' => ['school.structure.view', 'school.calendar.view'],
        'accountant' => ['school.structure.view', 'school.calendar.view'],
        'facilitator' => ['school.structure.view', 'app.sections.view', 'school.calendar.view'],
        'librarian' => ['school.structure.view', 'school.calendar.view'],
        'parent' => ['school.calendar.view'],
        'student' => ['school.calendar.view'],
    ],
    'nav' => [
        ['group' => 'school', 'route' => 'school.setup.years', 'labelKey' => 'school.nav.setup', 'icon' => 'settings', 'permission' => 'school.structure.view', 'active' => 'school.setup.*'],
    ],
    'settings' => [
        // The days of the week the school teaches, one list for students and staff (S5); Saturday is off by default
        // (owner). Saved by SaveWeekdays, which also refuses a day given twice and stores them in week order.
        'school.weekdays' => ['type' => 'list', 'default' => ['mon', 'tue', 'wed', 'thu', 'fri'], 'rules' => ['array', 'min:1', 'max:7', 'in:'.implode(',', array_column(Weekday::cases(), 'value'))], 'permission' => 'school.calendar.manage'],
    ],
    'provider' => SchoolServiceProvider::class,
];
