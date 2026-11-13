<?php

declare(strict_types=1);

use App\Modules\People\PeopleServiceProvider;

$manage = [
    'people.staff.view', 'people.staff.manage', 'people.student.view', 'people.student.manage',
    'people.student.import', 'people.enrolment.promote',
];

return [
    'key' => 'people',
    'tier' => 'core',
    'dependsOn' => ['school'],
    'permissions' => [
        'people.staff.view' => 'permission.people.staff.view',
        'people.staff.manage' => 'permission.people.staff.manage',
        'people.student.view' => 'permission.people.student.view',
        'people.student.manage' => 'permission.people.student.manage',
        'people.student.import' => 'permission.people.student.import',
        'people.enrolment.promote' => 'permission.people.enrolment.promote',
        // The parent and student apps: their own children, their own record.
        'app.children.view' => 'permission.app.children.view',
        'app.student.self' => 'permission.app.student.self',
    ],
    'roleGrants' => [
        'school_admin' => $manage,
        // Support acts for the school admin, except granting support access itself (a Platform permission).
        'support' => $manage,
        'principal' => ['people.staff.view', 'people.student.view'],
        'facilitator' => ['people.student.view'],
        'parent' => ['app.children.view'],
        'student' => ['app.student.self'],
    ],
    'nav' => [],
    'provider' => PeopleServiceProvider::class,
];
